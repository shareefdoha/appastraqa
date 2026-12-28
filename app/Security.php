<?php
/**
 * CSRF tokens, login rate limiting, temporary passwords and HTML sanitising.
 */
declare(strict_types=1);

defined('KNZ_APP') or exit;

final class KnzSecurity
{
    const MAX_FAILS_PER_ACCOUNT = 5;   // per e-mail + IP
    const MAX_FAILS_PER_IP = 20;       // any e-mail from one IP
    const WINDOW_MINUTES = 15;

    /* ---------- CSRF ---------- */

    public static function csrfToken(): string
    {
        KnzAuth::startSession();
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public static function csrfValid($token): bool
    {
        KnzAuth::startSession();
        return is_string($token) && $token !== '' && !empty($_SESSION['csrf'])
            && hash_equals($_SESSION['csrf'], $token);
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="csrf" value="' . knz_e(self::csrfToken()) . '">';
    }

    /* ---------- Login rate limiting ---------- */

    public static function clientIp(): string
    {
        return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    }

    /** Minutes the caller still has to wait, or 0 when a login attempt is allowed. */
    public static function loginBlockedFor(PDO $db, string $email): int
    {
        $ip = self::clientIp();
        $email = mb_substr($email, 0, 160);
        $since = date('Y-m-d H:i:s', time() - self::WINDOW_MINUTES * 60);

        $q = $db->prepare('SELECT COUNT(*) AS n, MIN(attempted_at) AS first FROM knz_login_attempts WHERE success = 0 AND ip = ? AND email = ? AND attempted_at > ?');
        $q->execute([$ip, $email, $since]);
        $account = $q->fetch();

        $q = $db->prepare('SELECT COUNT(*) AS n, MIN(attempted_at) AS first FROM knz_login_attempts WHERE success = 0 AND ip = ? AND attempted_at > ?');
        $q->execute([$ip, $since]);
        $byIp = $q->fetch();

        $first = null;
        if ((int) $account['n'] >= self::MAX_FAILS_PER_ACCOUNT) {
            $first = $account['first'];
        } elseif ((int) $byIp['n'] >= self::MAX_FAILS_PER_IP) {
            $first = $byIp['first'];
        }
        if ($first === null) {
            return 0;
        }
        $remaining = strtotime($first) + self::WINDOW_MINUTES * 60 - time();
        return max(1, (int) ceil($remaining / 60));
    }

    public static function recordLogin(PDO $db, string $email, bool $success): void
    {
        $ip = self::clientIp();
        $email = mb_substr($email, 0, 160);
        $db->prepare('INSERT INTO knz_login_attempts (ip, email, success, attempted_at) VALUES (?, ?, ?, ?)')
            ->execute([$ip, $email, $success ? 1 : 0, date('Y-m-d H:i:s')]);
        if ($success) {
            // A successful sign-in clears that account's failures from this address.
            $db->prepare('DELETE FROM knz_login_attempts WHERE success = 0 AND ip = ? AND email = ?')->execute([$ip, $email]);
        }
        if (random_int(1, 50) === 1) {
            $db->prepare('DELETE FROM knz_login_attempts WHERE attempted_at < ?')->execute([date('Y-m-d H:i:s', time() - 7 * 86400)]);
        }
    }

    public static function log(PDO $db, string $userId, string $action, string $detail = ''): void
    {
        try {
            $db->prepare('INSERT INTO knz_activity_log (user_id, action, detail, ip, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$userId, $action, mb_substr($detail, 0, 255), self::clientIp(), date('Y-m-d H:i:s')]);
        } catch (Throwable $e) {
            error_log('KNZ activity log failed: ' . $e->getMessage());
        }
    }

    public static function tempPassword(int $length = 14): string
    {
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnpqrstuvwxyz';
        $digits = '23456789';
        $all = $upper . $lower . $digits;
        $chars = [
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
        ];
        for ($i = count($chars); $i < max(3, $length); $i++) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }
        return implode('', $chars);
    }

    /* ---------- Input cleaning ---------- */

    public static function validId($id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1;
    }

    public static function str($value, int $max): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        return mb_substr(trim((string) $value), 0, $max);
    }

    /**
     * Keeps only safe text-formatting declarations from a style attribute (colour,
     * highlight, bold, italic, underline, capitals); everything else is dropped.
     * Mirrors cleanStyle() in assets/js/core/state.js.
     */
    public static function cleanStyle(string $value): string
    {
        $colour = '/^(#[0-9a-f]{3,8}|[a-z]+|rgba?\([\d\s.,%]+\))$/i';
        $decoration = '/^(none|underline|line-through)( (underline|line-through))?$/i';
        $rules = [
            'color' => $colour,
            'background-color' => $colour,
            'font-weight' => '/^(bold|bolder|normal|[1-9]00)$/i',
            'font-style' => '/^(italic|normal)$/i',
            'text-decoration' => $decoration,
            'text-decoration-line' => $decoration,
            'text-transform' => '/^(uppercase|lowercase|capitalize|none)$/i',
        ];
        $out = [];
        foreach (explode(';', $value) as $declaration) {
            $colon = strpos($declaration, ':');
            if ($colon === false) {
                continue;
            }
            $key = strtolower(trim(substr($declaration, 0, $colon)));
            $val = preg_replace('/\s+/', ' ', trim(str_ireplace('!important', '', substr($declaration, $colon + 1))));
            if ($key === 'background') {
                if (preg_match('/#[0-9a-f]{3,8}\b|rgba?\([\d\s.,%]+\)/i', $val, $m)) {
                    $val = $m[0];
                } elseif (!preg_match('/^[a-z]+$/i', $val)) {
                    $val = '';
                }
                $key = 'background-color';
            }
            if (isset($rules[$key]) && $val !== '' && preg_match($rules[$key], $val)) {
                $out[] = $key . ': ' . $val;
            }
        }
        return implode('; ', $out);
    }

    public static function sanitizeHtml(string $html): string
    {
        if ($html === '' || strpos($html, '<') === false) {
            return $html;
        }
        if (!class_exists('DOMDocument')) {
            // Safe fallback: strip all tags except text-only formatting and strip every attribute.
            $html = strip_tags($html, '<p><br><div><strong><b><u><em><i><span><mark><ul><ol><li>');
            return (string) preg_replace('/<(\/?[a-z]+)\b[^>]*>/i', '<$1>', $html);
        }
        $allowed = ['p', 'br', 'div', 'strong', 'b', 'u', 'em', 'i', 'span', 'mark', 'a', 'ul', 'ol', 'li'];
        $remove = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'form', 'meta', 'link', 'img', 'math', 'template', 'noscript', 'base', 'head', 'title'];

        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$body) {
            return '';
        }
        $nodes = [];
        foreach ($body->getElementsByTagName('*') as $node) {
            $nodes[] = $node;
        }
        foreach ($nodes as $node) {
            if (!$node->parentNode) {
                continue;
            }
            $tag = strtolower($node->nodeName);
            if (in_array($tag, $remove, true)) {
                $node->parentNode->removeChild($node);
                continue;
            }
            if (!in_array($tag, $allowed, true)) {
                while ($node->firstChild) {
                    $node->parentNode->insertBefore($node->firstChild, $node);
                }
                $node->parentNode->removeChild($node);
                continue;
            }
            $attributes = [];
            foreach ($node->attributes as $attribute) {
                $attributes[] = $attribute->nodeName;
            }
            foreach ($attributes as $name) {
                $value = $node->getAttribute($name);
                $lower = strtolower($name);
                if ($lower === 'href' && $tag === 'a' && preg_match('#^https?://#i', $value)) {
                    continue;
                }
                if ($lower === 'target' && $tag === 'a' && $value === '_blank') {
                    continue;
                }
                if ($lower === 'rel' && $tag === 'a') {
                    continue;
                }
                if ($lower === 'style') {
                    $style = self::cleanStyle($value);
                    if ($style !== '') {
                        $node->setAttribute('style', $style);
                        continue;
                    }
                }
                $node->removeAttribute($name);
            }
            if ($tag === 'a') {
                $node->setAttribute('rel', 'noopener noreferrer');
            }
        }
        $out = '';
        foreach ($body->childNodes as $child) {
            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) {
                continue;
            }
            $out .= $doc->saveHTML($child);
        }
        return $out;
    }
}

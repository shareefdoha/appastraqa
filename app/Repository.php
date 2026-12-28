<?php
/**
 * Loads the workspace records for the browser app and applies the changes it sends back.
 * Every write is validated, permission-checked and executed with prepared statements.
 */
declare(strict_types=1);

defined('KNZ_APP') or exit;

final class KnzForbidden extends RuntimeException
{
}

final class KnzInvalid extends RuntimeException
{
}

final class KnzConflict extends RuntimeException
{
}

final class KnzRepository
{
    const SETTING_KEYS = ['vat', 'prefix', 'next', 'footer', 'phone', 'email', 'paymentTerms', 'incoterms', 'currencies', 'closingMessage', 'closingLine', 'productGroups', 'intro', 'shareSubject', 'shareEmail', 'shareWhatsapp', 'followDefault', 'followWeekStart'];
    /** Follow-ups page (Settings): the filter it opens with, and the first day of its week (0 = Sunday). The first entry is the default. */
    const FOLLOW_DEFAULTS = ['day', 'week', 'month', 'pending', 'overdue', 'upcoming', 'none'];
    const FOLLOW_WEEK_STARTS = ['1', '0', '6'];
    /** Payment terms offered in the customer and quotation forms, one per line. */
    const DEFAULT_PAYMENT_TERMS = "As agreed.\n100% advance payment.\n30 days credit from invoice date.";
    /** Currency master: one "CODE|Name" per line; the name is printed in PDF totals. */
    const DEFAULT_CURRENCIES = "AED|AE Dirhams\nUSD|US Dollar\nEUR|Euro\nQAR|Qatari Riyal\nGBP|Pound Sterling";
    /** Printed after the terms on every quotation PDF (Settings > Quotation closing). */
    const DEFAULT_CLOSING_MESSAGE = 'We hope that the above offer meets your requirements, and look forward to receiving your valuable Purchase Order. If you need any further details or clarification, please feel free to contact us.';
    /** Introduction printed above the items on every quotation PDF (Settings). */
    const DEFAULT_INTRO = 'Thank you for the opportunity to quote for your requirement, our most competitive offer with relevant terms and conditions is as follows, if there is any clarification, feel free to contact us.';
    const ORDER_TYPES = ['Sales Order', 'Customer Purchase Order'];
    const ID_KEYS = ['id', 'customerId', 'productId', 'sourceQuoteId'];

    /** @var PDO */
    private $db;

    /** New version numbers of the quotations saved by the last apply(), keyed by id. */
    private $versions = [];
    /** Activity log of each quotation saved in this request, returned so the browser shows it at once. */
    private $logs = [];

    /** Admin import: replace records without the concurrent-edit check. */
    private $force = false;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /* ---------- Reading ---------- */

    public function settings(): array
    {
        $out = ['vat' => 5, 'prefix' => 'RT/04', 'next' => 1, 'footer' => '', 'phone' => '', 'email' => '', 'paymentTerms' => self::DEFAULT_PAYMENT_TERMS, 'incoterms' => 'EXW, AJMAN, U.A.E.', 'currencies' => self::DEFAULT_CURRENCIES, 'closingMessage' => self::DEFAULT_CLOSING_MESSAGE, 'closingLine' => 'Appreciate your business!', 'intro' => self::DEFAULT_INTRO, 'productGroups' => '', 'shareSubject' => '', 'shareEmail' => '', 'shareWhatsapp' => '', 'followDefault' => self::FOLLOW_DEFAULTS[0], 'followWeekStart' => self::FOLLOW_WEEK_STARTS[0]];
        // Product groups start as the groups the catalogue already uses, until the list is saved from Settings.
        $out['productGroups'] = implode("\n", $this->db->query("SELECT DISTINCT TRIM(product_group) FROM knz_products WHERE TRIM(product_group) <> '' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN));
        $rows = $this->db->query("SELECT name, value FROM knz_settings WHERE name LIKE 'app.%'")->fetchAll();
        foreach ($rows as $row) {
            $key = substr($row['name'], 4);
            if (in_array($key, self::SETTING_KEYS, true)) {
                $out[$key] = in_array($key, ['vat', 'next'], true) ? $row['value'] + 0 : (string) $row['value'];
            }
        }
        return $out;
    }

    public function putSetting(string $name, ?string $value): void
    {
        $this->db->prepare('INSERT INTO knz_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
            ->execute([$name, $value]);
    }

    /** The team list is visible to accounts that manage users; everyone else sees just their own account. */
    public function users(?array $viewer = null): array
    {
        $out = [];
        $names = [];
        foreach ($this->roles() as $r) {
            $names[$r['id']] = $r['name'];
        }
        foreach ($this->db->query('SELECT * FROM knz_users ORDER BY seq') as $u) {
            if ($viewer !== null && !KnzAuth::allows($viewer, 'manageUsers') && $u['id'] !== $viewer['id']) {
                continue;
            }
            $super = $u['role'] === 'Admin';
            $roleId = $super ? 'super' : KnzAuth::roleIdFor($u);
            $out[] = [
                'id' => $u['id'],
                'name' => $u['name'],
                'email' => $u['email'],
                'mobile' => (string) ($u['mobile'] ?? ''),
                'role' => $u['role'],
                'roleId' => $roleId,
                'roleName' => $super ? 'Super Admin' : ($names[$roleId] ?? 'Viewer'),
                'active' => (bool) $u['active'],
                'resetRequestedAt' => $u['reset_requested_at'],
                'mustChange' => (bool) $u['must_change_password'],
                'noPassword' => !$u['password_hash'],
                'lastLoginAt' => $u['last_login_at'],
            ];
        }
        return $out;
    }

    /** Every role (built-in roles first, then custom ones) with the number of users holding it. */
    public function roles(): array
    {
        $dbRoles = [];
        foreach ($this->db->query('SELECT id, name, modules, actions FROM knz_roles ORDER BY seq') as $row) {
            $dbRoles[$row['id']] = KnzAuth::roleFromRow($row);
        }
        $out = [];
        foreach (KnzAuth::BUILTIN_ROLES as $id => $def) {
            $out[$id] = $dbRoles[$id] ?? (['id' => $id, 'builtin' => true] + KnzAuth::cleanRole($def));
        }
        foreach ($dbRoles as $id => $r) {
            if (!isset($out[$id])) {
                $out[$id] = $r;
            }
        }
        foreach ($out as $id => $r) {
            $out[$id]['users'] = 0;
        }
        foreach ($this->db->query('SELECT role, role_id FROM knz_users') as $u) {
            if ($u['role'] !== 'Admin') {
                $id = KnzAuth::roleIdFor($u);
                if (isset($out[$id])) {
                    $out[$id]['users']++;
                }
            }
        }
        return array_values($out);
    }

    /** The complete data object the browser app works with. */
    public function all(?array $viewer = null): array
    {
        $customers = [];
        foreach ($this->db->query("SELECT id, company, address, contact, email, phone, contact2, email2, phone2, trn, payment_terms AS paymentTerms, active, DATE_FORMAT(created_at, '%Y-%m-%d') AS date FROM knz_customers ORDER BY seq") as $c) {
            $c['address'] = (string) $c['address'];
            $c['active'] = (bool) $c['active'];
            $customers[] = $c;
        }
        $products = [];
        foreach ($this->db->query('SELECT id, code, name, specs, brand, product_group, origin, unit, price, category, active, description, datasheet_name, datasheet_size, video_url FROM knz_products ORDER BY seq') as $p) {
            $p['group'] = (string) $p['product_group'];
            unset($p['product_group']);
            // The PDF itself is streamed by api/datasheet.php; the app only needs to know that one exists.
            if ((string) $p['datasheet_name'] !== '') {
                $p['datasheet'] = ['name' => (string) $p['datasheet_name'], 'size' => (int) $p['datasheet_size']];
            }
            unset($p['datasheet_name'], $p['datasheet_size']);
            $p['video'] = (string) $p['video_url'];
            unset($p['video_url']);
            $p['price'] = $p['price'] + 0;
            $p['active'] = (bool) $p['active'];
            $p['specs'] = (string) $p['specs'];
            $p['description'] = (string) $p['description'];
            if ($p['category'] === null) {
                unset($p['category']);
            }
            $products[] = $p;
        }
        $quotes = [];
        $own = function (array $row) use ($viewer): bool {
            // Without "See everyone's records" a user only gets the quotations and orders they created.
            return $viewer === null || KnzAuth::allows($viewer, 'seeAll') || (string) $row['created_by'] === (string) $viewer['id'];
        };
        foreach ($this->db->query('SELECT payload, created_by FROM knz_quotations ORDER BY seq') as $row) {
            $doc = json_decode($row['payload'], true);
            if (is_array($doc) && $own($row)) {
                $doc['createdBy'] = (string) $row['created_by']; // who created it, for the dashboards
                $quotes[] = $doc;
            }
        }
        $orders = [];
        foreach ($this->db->query('SELECT payload, created_by FROM knz_orders ORDER BY seq') as $row) {
            $doc = json_decode($row['payload'], true);
            if (is_array($doc) && $own($row)) {
                $doc['createdBy'] = (string) $row['created_by'];
                $orders[] = $doc;
            }
        }
        if ($viewer !== null) {
            // Areas with no access are not sent. Customers and products are still sent to anyone who
            // can see quotations or orders, because those documents are built from them.
            $documents = KnzAuth::can($viewer, 'quotes', 'view') || KnzAuth::can($viewer, 'orders', 'view');
            $quotes = KnzAuth::can($viewer, 'quotes', 'view') ? $quotes : [];
            $orders = KnzAuth::can($viewer, 'orders', 'view') ? $orders : [];
            $customers = $documents || KnzAuth::can($viewer, 'customers', 'view') ? $customers : [];
            $products = $documents || KnzAuth::can($viewer, 'products', 'view') ? $products : [];
        }
        return [
            'settings' => $this->settings(),
            'customers' => $customers,
            'products' => $products,
            'quotes' => $quotes,
            'orders' => $orders,
            'users' => $this->users($viewer),
            'roles' => $viewer === null || KnzAuth::allows($viewer, 'manageUsers') ? $this->roles() : [],
        ];
    }

    /* ---------- Writing ---------- */

    /**
     * Apply a change set from the browser:
     *   { settings?: {...}, customers|products|quotes|orders|users?: { upsert: [...], remove: [ids] } }
     * Returns messages to show the administrator (temporary passwords).
     */
    public function apply(array $changes, array $actor): array
    {
        $messages = [];
        $this->versions = [];
        $this->logs = [];
        if (!KnzAuth::canEdit($actor)) {
            throw new KnzForbidden('Your account can view records but cannot change them.');
        }
        // An import replaces every record; only roles with the Import action may do that.
        $wantForce = !empty($changes['force']);
        if ($wantForce && !KnzAuth::allows($actor, 'import')) {
            throw new KnzForbidden('Your role cannot import records.');
        }
        $this->force = $wantForce;
        $staleDatasheets = [];

        $this->db->beginTransaction();
        try {
            if (isset($changes['settings']) || isset($changes['quotes'])) {
                // One save at a time may use the quotation sequence. This must be the first read of the
                // transaction, so everything read after it includes the save that held the lock before.
                $this->db->query("SELECT value FROM knz_settings WHERE name = 'app.next' FOR UPDATE")->fetchAll();
            }
            if (isset($changes['settings']) && is_array($changes['settings'])) {
                $this->applySettings($changes['settings'], KnzAuth::allows($actor, 'changeSettings') || ($this->force && KnzAuth::isAdmin($actor)),
                    KnzAuth::allows($actor, 'add') || KnzAuth::allows($actor, 'createOrders'),
                    KnzAuth::can($actor, 'customers', 'edit') && (KnzAuth::allows($actor, 'add') || KnzAuth::allows($actor, 'edit')),
                    !$this->force && !empty($changes['quotes']['upsert']));
            }
            foreach (['customers', 'products', 'quotes', 'orders'] as $type) {
                if (!isset($changes[$type]) || !is_array($changes[$type])) {
                    continue;
                }
                $upsert = $this->listOf($changes[$type], 'upsert');
                $remove = $this->listOf($changes[$type], 'remove');
                foreach ($remove as $id) {
                    if (KnzSecurity::validId($id)) {
                        $this->checkRecord($type, $id, $actor, true);
                        $stale = null;
                        if ($type === 'products') {
                            $f = $this->db->prepare('SELECT datasheet_file FROM knz_products WHERE id = ?');
                            $f->execute([$id]);
                            $stale = (string) $f->fetchColumn();
                        }
                        $this->db->prepare('DELETE FROM ' . $this->table($type) . ' WHERE id = ?')->execute([$id]);
                        if ($stale) {
                            $staleDatasheets[] = $stale;
                        }
                    }
                }
                foreach ($upsert as $entry) {
                    if (!is_array($entry)) {
                        throw new KnzInvalid('Invalid record.');
                    }
                    $this->checkRecord($type, (string) ($entry['id'] ?? ''), $actor, false);
                    $this->{'save' . ucfirst(rtrim($type, 's'))}($entry, $actor);
                }
            }
            if (isset($changes['roles']) && is_array($changes['roles'])) {
                if (!KnzAuth::allows($actor, 'manageUsers')) {
                    throw new KnzForbidden('Your role cannot manage users or roles.');
                }
                $this->applyRoles($changes['roles'], $actor);
            }
            if (isset($changes['users']) && is_array($changes['users'])) {
                if (!KnzAuth::allows($actor, 'manageUsers')) {
                    throw new KnzForbidden('Your role cannot manage users.');
                }
                $messages = $this->applyUsers($changes['users'], $actor);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        foreach ($staleDatasheets as $stale) {
            self::deleteDatasheetFile($stale);
        }
        if ($this->force) {
            KnzSecurity::log($this->db, (string) $actor['id'], 'data_imported', 'JSON workspace import');
        }
        return ['messages' => $messages, 'versions' => ['quotes' => $this->versions], 'logs' => ['quotes' => $this->logs]];
    }

    /**
     * Role checks for one record: the module must not be view-only, a new record needs Add
     * (Create orders for orders), a change needs Edit, a removal needs Delete, and without
     * "See everyone's records" only the user's own quotations and orders may be touched.
     */
    private function checkRecord(string $type, string $id, array $actor, bool $removing): void
    {
        if (KnzAuth::isAdmin($actor)) {
            if ($removing && $type === 'customers' && !$this->force) {
                $this->customerNotInUse($id);
            }
            return;
        }
        $labels = ['customers' => 'customers', 'products' => 'products', 'quotes' => 'quotations', 'orders' => 'orders / POs'];
        if ($removing && $type === 'quotes') {
            throw new KnzForbidden('Only a Super Admin can delete quotations.');
        }
        if (!KnzAuth::can($actor, $type, 'edit')) {
            throw new KnzForbidden('Your account can view ' . $labels[$type] . ' but cannot change them.');
        }
        if ($this->force) {
            return;
        }
        $owned = in_array($type, ['quotes', 'orders'], true);
        $q = $this->db->prepare('SELECT ' . ($owned ? 'created_by' : 'id') . ' FROM ' . $this->table($type) . ' WHERE id = ?');
        $q->execute([$id]);
        $row = $q->fetch();
        if ($row && $owned && !KnzAuth::allows($actor, 'seeAll') && (string) $row['created_by'] !== (string) $actor['id']) {
            throw new KnzForbidden('Your role can only change ' . $labels[$type] . ' you created.');
        }
        if ($removing) {
            if (!KnzAuth::allows($actor, 'delete')) {
                throw new KnzForbidden('Your role cannot delete ' . $labels[$type] . '.');
            }
            if ($type === 'customers') {
                $this->customerNotInUse($id);
            }
            return;
        }
        if ($row && !KnzAuth::allows($actor, 'edit')) {
            throw new KnzForbidden('Your role can add ' . $labels[$type] . ' but cannot edit existing ones.');
        }
        if (!$row && $type === 'orders' && !KnzAuth::allows($actor, 'createOrders')) {
            throw new KnzForbidden('Your role cannot create orders.');
        }
        if (!$row && $type !== 'orders' && !KnzAuth::allows($actor, 'add')) {
            throw new KnzForbidden('Your role cannot add ' . $labels[$type] . '.');
        }
    }

    private function customerNotInUse(string $id): void
    {
        $q = $this->db->prepare('SELECT COUNT(*) FROM knz_quotations WHERE customer_id = ?');
        $q->execute([$id]);
        $n = (int) $q->fetchColumn();
        if ($n > 0) {
            throw new KnzInvalid('This customer is used by ' . $n . ' quotation' . ($n === 1 ? '' : 's') . ' and cannot be deleted.');
        }
        $o = $this->db->prepare('SELECT COUNT(*) FROM knz_orders WHERE customer_id = ?');
        $o->execute([$id]);
        $on = (int) $o->fetchColumn();
        if ($on > 0) {
            throw new KnzInvalid('This customer is used by ' . $on . ' order' . ($on === 1 ? '' : 's') . ' and cannot be deleted.');
        }
    }

    /* ---------- Product data sheets (PDF files in storage/datasheets) ---------- */

    const DATASHEET_MAX_BYTES = 15728640; // 15 MB

    public static function datasheetDir(): string
    {
        return KNZ_STORAGE . '/datasheets';
    }

    public static function deleteDatasheetFile(string $file): void
    {
        if (preg_match('/^[a-f0-9]{32}\.pdf$/', $file)) {
            @unlink(self::datasheetDir() . '/' . $file);
        }
    }

    /** Stored data sheet of a product: ['file','name','size'] or null. */
    public function datasheet(string $productId): ?array
    {
        $q = $this->db->prepare('SELECT datasheet_file AS file, datasheet_name AS name, datasheet_size AS size FROM knz_products WHERE id = ?');
        $q->execute([$productId]);
        $row = $q->fetch();
        return $row && $row['file'] !== '' && preg_match('/^[a-f0-9]{32}\.pdf$/', (string) $row['file']) ? $row : null;
    }

    /** Store an uploaded PDF as the product's data sheet, replacing any earlier one. Returns ['name','size']. */
    public function saveDatasheet(string $productId, array $upload): array
    {
        if (!KnzSecurity::validId($productId)) {
            throw new KnzInvalid('Unknown product.');
        }
        $code = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
            throw new KnzInvalid('The data sheet is too large. The limit is 15 MB.');
        }
        if ($code !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($upload['tmp_name'] ?? ''))) {
            throw new KnzInvalid('The data sheet could not be uploaded. Please try again.');
        }
        $size = (int) $upload['size'];
        if ($size < 8 || $size > self::DATASHEET_MAX_BYTES) {
            throw new KnzInvalid('The data sheet must be a PDF of 15 MB or less.');
        }
        $h = fopen($upload['tmp_name'], 'rb');
        $head = $h ? (string) fread($h, 5) : '';
        if ($h) {
            fclose($h);
        }
        if ($head !== '%PDF-') {
            throw new KnzInvalid('The data sheet must be a PDF file.');
        }
        $dir = self::datasheetDir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create the data sheet folder.');
        }
        $file = bin2hex(random_bytes(16)) . '.pdf';
        if (!move_uploaded_file($upload['tmp_name'], $dir . '/' . $file)) {
            throw new RuntimeException('Cannot store the data sheet.');
        }
        $name = preg_replace('#[\x00-\x1f\\\\/:*?"<>|]+#u', '-', (string) ($upload['name'] ?? 'datasheet.pdf'));
        $name = trim(mb_substr((string) $name, 0, 200)) ?: 'datasheet.pdf';
        if (!preg_match('/\.pdf$/i', $name)) {
            $name .= '.pdf';
        }
        $oldFile = '';
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT datasheet_file FROM knz_products WHERE id = ? FOR UPDATE');
            $q->execute([$productId]);
            $row = $q->fetch();
            if (!$row) {
                throw new KnzInvalid('Save the product before uploading its data sheet.');
            }
            $oldFile = (string) $row['datasheet_file'];
            $this->db->prepare('UPDATE knz_products SET datasheet_file = ?, datasheet_name = ?, datasheet_size = ? WHERE id = ?')
                ->execute([$file, $name, $size, $productId]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            self::deleteDatasheetFile($file);
            throw $e;
        }
        if ($oldFile !== '' && $oldFile !== $file) {
            self::deleteDatasheetFile($oldFile);
        }
        return ['name' => $name, 'size' => $size];
    }

    public function removeDatasheet(string $productId): void
    {
        if (!KnzSecurity::validId($productId)) {
            throw new KnzInvalid('Unknown product.');
        }
        $old = $this->datasheet($productId);
        $this->db->prepare("UPDATE knz_products SET datasheet_file = '', datasheet_name = '', datasheet_size = 0 WHERE id = ?")->execute([$productId]);
        if ($old) {
            self::deleteDatasheetFile($old['file']);
        }
    }

    private function listOf(array $block, string $key): array
    {
        $list = $block[$key] ?? [];
        if (!is_array($list)) {
            return [];
        }
        if (count($list) > 5000) {
            throw new KnzInvalid('Too many records in one request.');
        }
        return array_values($list);
    }

    private function table(string $type): string
    {
        $map = ['customers' => 'knz_customers', 'products' => 'knz_products', 'quotes' => 'knz_quotations', 'orders' => 'knz_orders'];
        return $map[$type];
    }

    /** One payment term per line: trimmed, no blanks or duplicates, at most 50 terms of 250 characters. */
    private static function cleanTerms(string $text, int $max = 50, int $len = 250): string
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $line = KnzSecurity::str($line, $len);
            if ($line !== '' && !in_array($line, $out, true)) {
                $out[] = $line;
            }
        }
        return implode("\n", array_slice($out, 0, $max));
    }

    /** Currency master: "CODE|Name" per line, enforcing 3-letter uppercase ISO-like codes. */
    private static function cleanCurrencies(string $text): string
    {
        $seen = [];
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $parts = explode('|', $line, 2);
            $code = strtoupper(trim((string) ($parts[0] ?? '')));
            if (!preg_match('/^[A-Z]{3}$/', $code) || isset($seen[$code])) {
                continue;
            }
            $name = KnzSecurity::str(str_replace(['|', '<', '>'], '', (string) ($parts[1] ?? '')), 60);
            $seen[$code] = true;
            $out[] = $code . '|' . ($name !== '' ? $name : $code);
            if (count($out) >= 50) {
                break;
            }
        }
        return $out ? implode("\n", $out) : self::DEFAULT_CURRENCIES;
    }

    private function applySettings(array $incoming, bool $admin, bool $numbers, bool $terms = false, bool $withQuotes = false): void
    {
        $current = $this->settings();
        $next = $current;
        foreach (self::SETTING_KEYS as $key) {
            if (!array_key_exists($key, $incoming)) {
                continue;
            }
            $raw = $incoming[$key];
            if ($key === 'vat') {
                $next[$key] = is_numeric($raw) ? min(100, max(0, (float) $raw)) : $current['vat'];
            } elseif ($key === 'next') {
                $next[$key] = is_numeric($raw) ? max(1, (int) $raw) : $current['next'];
            } elseif ($key === 'currencies') {
                $next[$key] = self::cleanCurrencies(is_scalar($raw) ? (string) $raw : '');
            } elseif ($key === 'paymentTerms' || $key === 'incoterms') {
                $next[$key] = self::cleanTerms(is_scalar($raw) ? (string) $raw : '');
            } elseif ($key === 'productGroups') {
                // Same length limit as a product's group field; cap total bytes to fit TEXT safely.
                $next[$key] = mb_strcut(self::cleanTerms(is_scalar($raw) ? (string) $raw : '', 500, 120), 0, 60000, 'UTF-8');
            } elseif ($key === 'followDefault' || $key === 'followWeekStart') {
                $allowed = $key === 'followDefault' ? self::FOLLOW_DEFAULTS : self::FOLLOW_WEEK_STARTS;
                $value = is_scalar($raw) ? (string) $raw : '';
                $next[$key] = in_array($value, $allowed, true) ? $value : $allowed[0];
            } else {
                $next[$key] = KnzSecurity::str($raw, in_array($key, ['closingMessage', 'intro', 'shareEmail', 'shareWhatsapp'], true) ? 2000 : 500);
            }
        }
        if ($withQuotes) {
            // Saving a quotation only ever moves the sequence forward; only the Settings page may lower it.
            $next['next'] = max((int) $current['next'], (int) $next['next']);
        }
        if (!$admin) {
            // Saving a new quotation advances the sequence; that is the only setting Sales may change.
            foreach (self::SETTING_KEYS as $key) {
                if ($key !== 'next' && !($key === 'paymentTerms' && $terms) && (string) $next[$key] !== (string) $current[$key]) {
                    throw new KnzForbidden('Your role cannot change settings.');
                }
            }
            $next['next'] = $numbers ? max((int) $current['next'], (int) $next['next']) : (int) $current['next'];
        }
        foreach (self::SETTING_KEYS as $key) {
            if ((string) $next[$key] !== (string) $current[$key] || ($admin && array_key_exists($key, $incoming) && $key !== 'productGroups')) {
                $this->putSetting('app.' . $key, (string) $next[$key]);
            }
        }
    }

    private function requireId(array $entry): string
    {
        if (!KnzSecurity::validId($entry['id'] ?? null)) {
            throw new KnzInvalid('A record has an invalid identifier.');
        }
        return $entry['id'];
    }

    private function saveCustomer(array $c, array $actor): void
    {
        $id = $this->requireId($c);
        $company = KnzSecurity::str($c['company'] ?? '', 250);
        if ($company === '') {
            throw new KnzInvalid('Enter a company name.');
        }
        $this->db->prepare(
            'INSERT INTO knz_customers (id, company, address, contact, email, phone, contact2, email2, phone2, trn, payment_terms, active, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP))
             ON DUPLICATE KEY UPDATE company = VALUES(company), address = VALUES(address), contact = VALUES(contact), email = VALUES(email), phone = VALUES(phone), contact2 = VALUES(contact2), email2 = VALUES(email2), phone2 = VALUES(phone2), trn = VALUES(trn), payment_terms = VALUES(payment_terms), active = VALUES(active)'
        )->execute([
            $id,
            $company,
            KnzSecurity::str($c['address'] ?? '', 1000),
            KnzSecurity::str($c['contact'] ?? '', 150),
            KnzSecurity::str($c['email'] ?? '', 254),
            KnzSecurity::str($c['phone'] ?? '', 60),
            KnzSecurity::str($c['contact2'] ?? '', 150),
            KnzSecurity::str($c['email2'] ?? '', 254),
            KnzSecurity::str($c['phone2'] ?? '', 60),
            KnzSecurity::str($c['trn'] ?? '', 40),
            KnzSecurity::str($c['paymentTerms'] ?? '', 250),
            array_key_exists('active', $c) && !$c['active'] ? 0 : 1,
            $this->addedDate($c['date'] ?? null),
        ]);
    }

    /**
     * The date a customer was added, as sent with the record (kept through JSON export / import).
     * Used only when the customer is first inserted; an existing customer's date never changes.
     */
    private function addedDate($date): ?string
    {
        if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        if ($date > date('Y-m-d', time() + 86400) || $date < '2000-01-01') {
            return null;
        }
        return $date === date('Y-m-d') ? date('Y-m-d H:i:s') : $date . ' 12:00:00';
    }

    private function saveProduct(array $p, array $actor): void
    {
        $id = $this->requireId($p);
        $code = KnzSecurity::str($p['code'] ?? '', 80);
        $name = KnzSecurity::str($p['name'] ?? '', 250);
        $unit = KnzSecurity::str($p['unit'] ?? '', 30);
        $price = is_numeric($p['price'] ?? null) ? round((float) $p['price'], 4) : -1;
        if ($code === '' || $name === '' || $unit === '') {
            throw new KnzInvalid('Product code, name and unit are required.');
        }
        if ($price < 0 || $price > 999999999999) {
            throw new KnzInvalid('Enter a valid price of zero or more.');
        }
        $q = $this->db->prepare('SELECT COUNT(*) FROM knz_products WHERE LOWER(code) = LOWER(?) AND id <> ?');
        $q->execute([$code, $id]);
        if ((int) $q->fetchColumn() > 0) {
            throw new KnzInvalid('This product code already exists. Please use a different code.');
        }
        $category = in_array($p['category'] ?? null, ['material', 'service', 'documentation'], true) ? $p['category'] : null;
        $video = self::youtubeUrl($p['video'] ?? '');
        if ($video === null) {
            throw new KnzInvalid('Enter a valid YouTube link for the product video (youtube.com or youtu.be), or leave it empty.');
        }
        // A client that does not send "video" (an older page) leaves the stored link as it is.
        $keepVideo = !array_key_exists('video', $p);
        $this->db->prepare(
            'INSERT INTO knz_products (id, code, name, specs, brand, product_group, origin, unit, price, category, active, description, video_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE code = VALUES(code), name = VALUES(name), specs = VALUES(specs), brand = VALUES(brand), product_group = VALUES(product_group), origin = VALUES(origin),
               unit = VALUES(unit), price = VALUES(price), category = VALUES(category), active = VALUES(active), description = VALUES(description)'
            . ($keepVideo ? '' : ', video_url = VALUES(video_url)')
        )->execute([
            $id,
            $code,
            $name,
            mb_strcut(KnzSecurity::str($p['specs'] ?? '', 20000), 0, 60000, 'UTF-8'),
            KnzSecurity::str($p['brand'] ?? '', 120),
            KnzSecurity::str($p['group'] ?? '', 120),
            KnzSecurity::str($p['origin'] ?? '', 120),
            $unit,
            $price,
            $category,
            array_key_exists('active', $p) && !$p['active'] ? 0 : 1,
            KnzSecurity::sanitizeHtml(is_string($p['description'] ?? null) ? mb_substr($p['description'], 0, 200000) : ''),
            $video,
        ]);
    }

    /**
     * A product video link: '' for none, the link (made https) when it points at a YouTube video,
     * or null when it is not a YouTube link.
     */
    public static function youtubeUrl($value): ?string
    {
        $url = is_string($value) ? trim($value) : '';
        if ($url === '') {
            return '';
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'https://' . $url;
        }
        if (strlen($url) > 500 || preg_match('#[\s<>"\'\x00-\x1f]#', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        $query = $parts['query'] ?? '';
        if ($host === 'youtu.be') {
            $ok = (bool) preg_match('#^/[\w-]{6,}/?$#', $path);
        } elseif (preg_match('#^((www|m|music)\.)?youtube(-nocookie)?\.com$#', $host)) {
            $ok = ($path === '/watch' && preg_match('#(^|&)v=[\w-]{6,}#', $query))
                || preg_match('#^/(shorts|embed|live|v)/[\w-]{6,}/?$#', $path)
                || ($path === '/playlist' && preg_match('#(^|&)list=[\w-]+#', $query));
        } else {
            $ok = false;
        }
        return $ok ? 'https' . substr($url, strpos($url, ':')) : null;
    }

    /**
     * Clean a quotation / order document: identifiers must be safe, rich-text is sanitised,
     * and the few values the interface prints without escaping are forced to safe types.
     */
    public static function cleanDocument($value, int $depth = 0)
    {
        if (!is_array($value)) {
            return is_string($value) ? mb_substr($value, 0, 200000) : $value;
        }
        if ($depth > 14) {
            return null;
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                if (strlen($key) > 64) {
                    continue;
                }
                if ($key === 'description') {
                    $out[$key] = is_string($item) ? KnzSecurity::sanitizeHtml(mb_substr($item, 0, 200000)) : '';
                    continue;
                }
                if (in_array($key, self::ID_KEYS, true)) {
                    $out[$key] = KnzSecurity::validId($item) ? $item : '';
                    continue;
                }
                if ($key === 'optionCode') {
                    // The letter of an alternative (A, B, ...): letters only.
                    $out[$key] = is_string($item) && preg_match('/^[A-Za-z]{1,10}$/', trim($item)) ? strtoupper(trim($item)) : null;
                    continue;
                }
                if ($key === 'revision') {
                    $out[$key] = max(1, (int) (is_scalar($item) ? $item : 1));
                    continue;
                }
                if ($key === 'documentType') {
                    if (in_array($item, self::ORDER_TYPES, true)) {
                        $out[$key] = $item;
                    }
                    continue;
                }
                if ($key === 'itemNumber' && is_numeric($item)) {
                    $out[$key] = $item + 0;
                    continue;
                }
            }
            $out[$key] = self::cleanDocument($item, $depth + 1);
        }
        return $out;
    }

    private function encode(array $doc): string
    {
        $json = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new KnzInvalid('The record contains invalid text.');
        }
        if (strlen($json) > 4 * 1024 * 1024) {
            throw new KnzInvalid('The record is too large to save.');
        }
        return $json;
    }

    private function saveQuote(array $q, array $actor): void
    {
        $id = $this->requireId($q);
        $q = self::cleanDocument($q);
        unset($q['documentType'], $q['createdBy']);
        $number = KnzSecurity::str($q['number'] ?? '', 190);
        if ($number === '') {
            throw new KnzInvalid('The quotation number is missing.');
        }
        if (!isset($q['items']) || !is_array($q['items'])) {
            $q['items'] = [];
        }
        if (count($q['items']) > 500) {
            throw new KnzInvalid('A quotation cannot have more than 500 lines.');
        }
        if (!isset($q['history']) || !is_array($q['history'])) {
            $q['history'] = [];
        }
        $q['revision'] = max(1, (int) ($q['revision'] ?? 1));

        // Concurrent-edit check: every save bumps _v; a save based on an older copy is refused.
        $check = $this->db->prepare('SELECT payload FROM knz_quotations WHERE id = ? FOR UPDATE');
        $check->execute([$id]);
        $stored = $check->fetchColumn();
        $storedVersion = 0;
        if ($stored !== false) {
            $old = json_decode((string) $stored, true);
            $storedVersion = (int) ($old['_v'] ?? 0);
            if (!$this->force && (int) ($q['_v'] ?? 0) < $storedVersion) {
                throw new KnzConflict('Quotation ' . $number . ' was changed by someone else after you opened it, so your change was not saved. Reopen it from Quotations to see the latest version. To keep edits that are still on screen, use Duplicate quotation and save them as a new quotation.');
            }
        }
        // Two quotations never share a number (two people saving a new one at the same time).
        if (!$this->force && ($stored === false || $number !== (string) ($old['number'] ?? ''))) {
            $taken = $this->db->prepare('SELECT id FROM knz_quotations WHERE number = ? AND id <> ? LIMIT 1 FOR UPDATE');
            $taken->execute([$number, $id]);
            if ($taken->fetchColumn() !== false) {
                throw new KnzConflict('Quotation number ' . $number . ' is already used by another quotation, so this was not saved. For a new quotation, press Save again to take the next free number.');
            }
        }
        // Remark typed for a changed follow-up date: goes to the activity log, never stays on the quotation.
        $remark = is_array($q['followUpRemark'] ?? null) ? $q['followUpRemark'] : [];
        unset($q['followUpRemark']);
        // The former Negotiation stage is part of Follow-up (a tab opened before the update may still send it).
        if (($q['status'] ?? '') === 'Negotiation') {
            $q['status'] = 'Follow-up';
        }
        // A quotation cannot become Lost without a reason. Ones marked Lost before this rule stay editable; other stages carry no reason.
        if (($q['status'] ?? '') === 'Lost') {
            $q['lostReason'] = KnzSecurity::str($q['lostReason'] ?? '', 250);
            $hadNoReason = ($old['status'] ?? '') === 'Lost' && trim((string) ($old['lostReason'] ?? '')) === '';
            if ($q['lostReason'] === '' && !$hadNoReason && !$this->force) {
                throw new KnzInvalid('Enter the reason this quotation was lost.');
            }
        } else {
            unset($q['lostReason']);
        }
        // Activity log: written only here and in logQuoteShare; whatever the browser sends is ignored.
        $previous = ($stored !== false && is_array($old ?? null)) ? $old : null;
        $q['log'] = $previous !== null && is_array($previous['log'] ?? null) ? $previous['log'] : [];
        if ($previous === null) {
            $q['log'][] = self::logEntry($actor, 'created', 'Quotation ' . $number . ' created');
        } else {
            if ((int) $q['revision'] > (int) ($previous['revision'] ?? 1)) {
                $q['log'][] = self::logEntry($actor, 'revised', 'Saved as revision ' . (int) $q['revision']);
            }
            $from = KnzSecurity::str($previous['followUpDate'] ?? '', 10);
            $to = KnzSecurity::str($q['followUpDate'] ?? '', 10);
            if ($from !== $to) {
                $entry = self::logEntry($actor, 'followup', $to === ''
                    ? 'Follow-up completed (was ' . self::displayDate($from) . ')'
                    : ($from === '' ? 'Follow-up date set to ' : 'Follow-up date changed: ' . self::displayDate($from) . ' → ') . self::displayDate($to));
                $text = KnzSecurity::str($remark['text'] ?? '', 500);
                if ($text !== '' && ($remark['date'] ?? null) === $to) {
                    $entry['remark'] = $text;
                }
                $q['log'][] = $entry;
            }
            $changes = self::quoteChanges($previous, $q);
            if ($changes !== '') {
                $q['log'][] = self::logEntry($actor, 'edited', $changes);
            }
        }
        $q['log'] = array_slice($q['log'], -300);

        $q['_v'] = $storedVersion + 1;
        $this->versions[$id] = $q['_v'];
        $this->logs[$id] = $q['log'];

        if (isset($q['vat']) && is_numeric($q['vat'])) {
            $q['vat'] = min(100, max(0, $q['vat'] + 0));
        }
        $this->db->prepare(
            'INSERT INTO knz_quotations (id, number, quote_date, customer_id, status, follow_up_date, revision, payload, created_by, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE number = VALUES(number), quote_date = VALUES(quote_date), customer_id = VALUES(customer_id), status = VALUES(status),
               follow_up_date = VALUES(follow_up_date), revision = VALUES(revision), payload = VALUES(payload), updated_by = VALUES(updated_by)'
        )->execute([
            $id,
            $number,
            KnzSecurity::str($q['date'] ?? '', 10),
            KnzSecurity::str($q['customerId'] ?? '', 64),
            KnzSecurity::str($q['status'] ?? 'Draft', 30),
            KnzSecurity::str($q['followUpDate'] ?? '', 10),
            $q['revision'],
            $this->encode($q),
            $actor['id'],
            $actor['id'],
        ]);
    }

    private static function displayDate(string $iso): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) ? $m[3] . '/' . $m[2] . '/' . $m[1] : $iso;
    }

    private static function logEntry(array $actor, string $action, string $detail): array
    {
        return [
            'at' => date('c'),
            'by' => (string) ($actor['id'] ?? ''),
            'name' => KnzSecurity::str((string) ($actor['name'] ?? ''), 100),
            'action' => $action,
            'detail' => KnzSecurity::str($detail, 300),
        ];
    }

    /** A short, readable list of what changed between two saved copies of a quotation ('' when nothing did). */
    private static function quoteChanges(array $old, array $new): string
    {
        $labels = ['customerId' => 'customer', 'date' => 'date', 'enquiry' => 'enquiry reference', 'currency' => 'currency',
            'vatPolicy' => 'VAT policy', 'vat' => 'VAT %', 'remarks' => 'remarks', 'quoteNote' => 'note', 'delivery' => 'incoterms',
            'availability' => 'availability', 'validity' => 'validity', 'payment' => 'payment terms', 'optionTerms' => 'option terms',
            'showVat' => 'VAT display', 'number' => 'reference number'];
        $out = [];
        $status = [(string) ($old['status'] ?? ''), (string) ($new['status'] ?? '')];
        if ($status[0] !== $status[1]) {
            $out[] = 'status ' . ($status[0] ?: '—') . ' → ' . ($status[1] ?: '—');
        }
        $reason = (string) ($new['lostReason'] ?? '');
        if ($reason !== '' && $reason !== (string) ($old['lostReason'] ?? '')) {
            $out[] = 'lost reason: ' . $reason;
        }
        foreach ($labels as $key => $label) {
            if (json_encode($old[$key] ?? null) !== json_encode($new[$key] ?? null)) {
                $out[] = $label;
            }
        }
        $lines = function (array $doc): array {
            $rows = [];
            foreach (is_array($doc['items'] ?? null) ? $doc['items'] : [] as $i) {
                if (!is_array($i)) {
                    continue;
                }
                $rows[(string) ($i['id'] ?? '')] = json_encode([$i['productId'] ?? '', $i['description'] ?? '', $i['quantity'] ?? $i['qty'] ?? '',
                    $i['unit'] ?? '', $i['unitPrice'] ?? $i['price'] ?? '', $i['discount'] ?? '', $i['category'] ?? '',
                    $i['itemNumber'] ?? '', $i['optionCode'] ?? '', !empty($i['isSelectedOption'])]);
            }
            return $rows;
        };
        $a = $lines($old);
        $b = $lines($new);
        $added = count(array_diff_key($b, $a));
        $removed = count(array_diff_key($a, $b));
        $changed = 0;
        foreach (array_intersect_key($b, $a) as $k => $v) {
            if ($a[$k] !== $v) {
                $changed++;
            }
        }
        foreach ([[$added, 'added'], [$removed, 'removed'], [$changed, 'changed']] as [$n, $word]) {
            if ($n > 0) {
                $out[] = $n . ' line' . ($n === 1 ? '' : 's') . ' ' . $word;
            }
        }
        return $out ? 'Edited: ' . implode(', ', $out) : '';
    }

    /** Record that a quotation was shared (email / WhatsApp). Does not change the edit version. */
    public function logQuoteShare(string $id, string $channel, string $to, array $actor): void
    {
        if (!KnzSecurity::validId($id)) {
            throw new KnzInvalid('Unknown quotation.');
        }
        $channel = $channel === 'whatsapp' ? 'WhatsApp' : 'email';
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT payload, created_by FROM knz_quotations WHERE id = ? FOR UPDATE');
            $q->execute([$id]);
            $row = $q->fetch();
            if (!$row) {
                throw new KnzInvalid('Save the quotation before sharing it.');
            }
            if (!KnzAuth::allows($actor, 'seeAll') && (string) $row['created_by'] !== (string) $actor['id']) {
                throw new KnzForbidden('You can only log shares for your own quotations.');
            }
            $doc = json_decode((string) $row['payload'], true);
            if (!is_array($doc)) {
                throw new KnzInvalid('This quotation could not be read.');
            }
            $to = KnzSecurity::str($to, 120);
            $existingLog = is_array($doc['log'] ?? null) ? $doc['log'] : [];
            $existingLog[] = self::logEntry($actor, 'shared', 'Shared by ' . $channel . ($to !== '' ? ' to ' . $to : ' (no recipient entered)'));
            if (count($existingLog) > 300) {
                // Keep non-share audit events (created/edited/revised) from being evicted by share logs.
                $audit = array_values(array_filter($existingLog, function ($e) { return ($e['action'] ?? '') !== 'shared'; }));
                $shares = array_values(array_filter($existingLog, function ($e) { return ($e['action'] ?? '') === 'shared'; }));
                $merged = array_merge(array_slice($audit, -200), array_slice($shares, -100));
                usort($merged, function ($a, $b) { return strcmp((string) ($a['at'] ?? ''), (string) ($b['at'] ?? '')); });
                $existingLog = $merged;
            }
            $doc['log'] = $existingLog;
            $this->db->prepare('UPDATE knz_quotations SET payload = ? WHERE id = ?')->execute([$this->encode($doc), $id]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        KnzSecurity::log($this->db, (string) $actor['id'], 'quote_shared', $id . ' ' . $channel);
    }

    /** Fingerprint of the quotation selection an order was created from (null for older orders). */
    public static function selectionHash($key): ?string
    {
        return is_string($key) && $key !== '' ? hash('sha256', $key) : null;
    }

    private function saveOrder(array $o, array $actor): void
    {
        $id = $this->requireId($o);
        $o = self::cleanDocument($o);
        unset($o['createdBy']);
        $number = KnzSecurity::str($o['number'] ?? '', 190);
        if ($number === '' || empty($o['documentType'])) {
            throw new KnzInvalid('The order document is incomplete.');
        }
        if (!isset($o['items']) || !is_array($o['items'])) {
            $o['items'] = [];
        }
        $sourceId = KnzSecurity::str($o['sourceQuoteId'] ?? '', 64);
        // One draft order per quotation selection and document type: repeated clicks,
        // a second tab or a second user get the existing order instead of a duplicate.
        $hash = self::selectionHash($o['selectionKey'] ?? null);
        if ($hash !== null) {
            $q = $this->db->prepare('SELECT number FROM knz_orders WHERE selection_hash = ? AND id <> ?');
            $q->execute([$hash, $id]);
            $other = $q->fetchColumn();
            if ($other !== false && $this->force) {
                $hash = null; // Admin import of an older export that already holds duplicates.
            } elseif ($other !== false) {
                throw new KnzInvalid('Draft order ' . $other . ' already exists for this quotation selection, so no duplicate was created.');
            }
        }
        $values = [
            $number,
            $o['documentType'],
            $sourceId,
            KnzSecurity::str($o['customerId'] ?? '', 64),
            KnzSecurity::str($o['status'] ?? 'Draft', 30),
            $hash,
            $this->encode($o),
            $actor['id'],
        ];
        $q = $this->db->prepare('SELECT COUNT(*) FROM knz_orders WHERE id = ? FOR UPDATE');
        $q->execute([$id]);
        if ((int) $q->fetchColumn() > 0) {
            $this->db->prepare(
                'UPDATE knz_orders SET number = ?, document_type = ?, source_quote_id = ?, customer_id = ?, status = ?, selection_hash = ?, payload = ?, updated_by = ? WHERE id = ?'
            )->execute(array_merge($values, [$id]));
            return;
        }
        // A new order needs items and a source quotation that is already saved on the server.
        if (!$this->force) {
            if (!$o['items']) {
                throw new KnzInvalid('An order needs at least one item.');
            }
            $q = $this->db->prepare('SELECT COUNT(*) FROM knz_quotations WHERE id = ?');
            $q->execute([$sourceId]);
            if ($sourceId === '' || (int) $q->fetchColumn() === 0) {
                throw new KnzInvalid('Save the source quotation before creating an order from it.');
            }
        }
        try {
            $this->db->prepare(
                'INSERT INTO knz_orders (number, document_type, source_quote_id, customer_id, status, selection_hash, payload, updated_by, created_by, id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute(array_merge($values, [$actor['id'], $id]));
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                // Another request created the same order a moment earlier.
                throw new KnzInvalid('A draft order already exists for this quotation selection, so no duplicate was created.');
            }
            throw $e;
        }
    }

    /* ---------- Roles and users (Manage users) ---------- */

    /** A role given or edited by someone who is not a Super Admin may not exceed that person's own rights. */
    private function withinActor(array $role, array $actor): bool
    {
        if (KnzAuth::isAdmin($actor)) {
            return true;
        }
        $mine = KnzAuth::access($actor);
        foreach ($role['modules'] as $m) {
            if (!in_array($m, $mine['modules'], true)) {
                return false;
            }
            if (in_array($m, $mine['viewOnly'], true) && !in_array($m, $role['viewOnly'], true)) {
                return false;
            }
        }
        return !array_diff($role['actions'], $mine['actions']);
    }

    private function roleUserCount(string $id): int
    {
        $n = 0;
        foreach ($this->db->query("SELECT role, role_id FROM knz_users WHERE role <> 'Admin'") as $u) {
            if (KnzAuth::roleIdFor($u) === $id) {
                $n++;
            }
        }
        return $n;
    }

    private function applyRoles(array $block, array $actor): void
    {
        foreach ($this->listOf($block, 'remove') as $id) {
            if (!KnzSecurity::validId($id)) {
                continue;
            }
            if (isset(KnzAuth::BUILTIN_ROLES[$id])) {
                throw new KnzForbidden('Built-in roles can be edited but not deleted.');
            }
            $n = $this->roleUserCount($id);
            if ($n > 0) {
                throw new KnzInvalid('This role is assigned to ' . $n . ' user' . ($n === 1 ? '' : 's') . '. Give them another role before deleting it.');
            }
            $old = KnzAuth::role($id);
            if ($old && !$this->withinActor($old, $actor)) {
                throw new KnzForbidden('You cannot delete a role with more rights than your own.');
            }
            $this->db->prepare('DELETE FROM knz_roles WHERE id = ?')->execute([$id]);
            KnzSecurity::log($this->db, $actor['id'], 'role_removed', $id);
        }
        foreach ($this->listOf($block, 'upsert') as $r) {
            if (!is_array($r)) {
                throw new KnzInvalid('Invalid role.');
            }
            $id = $this->requireId($r);
            if ($id === 'super') {
                throw new KnzForbidden('The Super Admin role always has every right and cannot be changed.');
            }
            $role = KnzAuth::cleanRole($r);
            if ($role['name'] === '') {
                throw new KnzInvalid('Enter a role name.');
            }
            foreach ($this->roles() as $other) {
                if ($other['id'] !== $id && strcasecmp($other['name'], $role['name']) === 0) {
                    throw new KnzInvalid('A role named ' . $role['name'] . ' already exists.');
                }
            }
            if (strcasecmp($role['name'], 'Super Admin') === 0) {
                throw new KnzInvalid('Choose a different name; Super Admin is reserved.');
            }
            $old = KnzAuth::role($id);
            if (!$this->withinActor($role, $actor) || ($old && !$this->withinActor($old, $actor))) {
                throw new KnzForbidden('You can only give a role rights that your own role has.');
            }
            $this->db->prepare(
                'INSERT INTO knz_roles (id, name, modules, actions) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE name = VALUES(name), modules = VALUES(modules), actions = VALUES(actions)'
            )->execute([$id, $role['name'], json_encode(['open' => $role['modules'], 'viewOnly' => $role['viewOnly']]), json_encode($role['actions'])]);
            KnzSecurity::log($this->db, $actor['id'], $old ? 'role_changed' : 'role_created', $role['name']);
        }
        KnzAuth::forgetAccess();
    }

    private function applyUsers(array $block, array $actor): array
    {
        $messages = [];
        $actorSuper = KnzAuth::isAdmin($actor);
        $load = function (string $id) {
            $q = $this->db->prepare('SELECT * FROM knz_users WHERE id = ?');
            $q->execute([$id]);
            return $q->fetch();
        };
        foreach ($this->listOf($block, 'remove') as $id) {
            if (!KnzSecurity::validId($id)) {
                continue;
            }
            if ($id === $actor['id']) {
                throw new KnzForbidden('You cannot remove your own account.');
            }
            $old = $load($id);
            if ($old && !$actorSuper) {
                if ($old['role'] === 'Admin') {
                    throw new KnzForbidden('Only a Super Admin can remove a Super Admin.');
                }
                $oldDef = KnzAuth::role(KnzAuth::roleIdFor($old));
                if ($oldDef && !$this->withinActor($oldDef, $actor)) {
                    throw new KnzForbidden('You cannot remove a user whose role has more rights than your own.');
                }
            }
            $this->db->prepare('DELETE FROM knz_users WHERE id = ?')->execute([$id]);
            KnzSecurity::log($this->db, $actor['id'], 'user_removed', $id);
        }
        foreach ($this->listOf($block, 'upsert') as $u) {
            if (!is_array($u)) {
                throw new KnzInvalid('Invalid user record.');
            }
            $id = $this->requireId($u);
            $name = KnzSecurity::str($u['name'] ?? '', 100);
            $email = strtolower(KnzSecurity::str($u['email'] ?? '', 160));
            $mobile = KnzSecurity::str($u['mobile'] ?? '', 40);
            // role "Admin" is Super Admin; otherwise roleId names the role (older clients send
            // only the role name Sales / Viewer, which maps to the built-in role).
            $super = ($u['role'] ?? '') === 'Admin';
            $given = is_string($u['roleId'] ?? null) ? $u['roleId'] : '';
            $roleId = $super ? 'super' : ($given !== '' && $given !== 'super' ? $given : (($u['role'] ?? '') === 'Viewer' ? 'role-viewer' : 'role-sales'));
            $roleDef = $super ? null : KnzAuth::role($roleId);
            if (!$super && !$roleDef) {
                throw new KnzInvalid('Choose a role for ' . ($name ?: 'this user') . '.');
            }
            $role = $super ? 'Admin' : (array_intersect(['add', 'edit', 'delete', 'createOrders'], $roleDef['actions']) ? 'Sales' : 'Viewer');
            $active = !empty($u['active']) ? 1 : 0;
            $reset = isset($u['resetRequestedAt']) && is_string($u['resetRequestedAt']) ? KnzSecurity::str($u['resetRequestedAt'], 40) : null;
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new KnzInvalid('Enter a name and a valid email address.');
            }
            $q = $this->db->prepare('SELECT COUNT(*) FROM knz_users WHERE email = ? AND id <> ?');
            $q->execute([$email, $id]);
            if ((int) $q->fetchColumn() > 0) {
                throw new KnzInvalid('Email address already exists');
            }
            $existing = $load($id);
            $oldRoleId = $existing ? ($existing['role'] === 'Admin' ? 'super' : KnzAuth::roleIdFor($existing)) : null;

            if ($id === $actor['id'] && (!$active || $roleId !== $oldRoleId)) {
                throw new KnzForbidden('You cannot disable or demote your own account, or change your own role.');
            }
            if (!$actorSuper) {
                if ($super || ($existing && $existing['role'] === 'Admin')) {
                    throw new KnzForbidden('Only a Super Admin can give or change Super Admin access.');
                }
                if ($existing && $id !== $actor['id']) {
                    $existingDef = KnzAuth::role(KnzAuth::roleIdFor($existing));
                    if ($existingDef && !$this->withinActor($existingDef, $actor)) {
                        throw new KnzForbidden('You cannot change a user whose role has more rights than your own.');
                    }
                }
                if ($roleId !== $oldRoleId && !$this->withinActor($roleDef, $actor)) {
                    throw new KnzForbidden('You can only give a role with rights that your own role has.');
                }
            }
            $dbRoleId = $super ? null : $roleId;
            if (!$existing) {
                $password = KnzSecurity::tempPassword();
                $this->db->prepare('INSERT INTO knz_users (id, name, email, mobile, role, role_id, active, permissions, password_hash, must_change_password, reset_requested_at, temp_password_at) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?, 1, NULL, ?)')
                    ->execute([$id, $name, $email, $mobile, $role, $dbRoleId, $active, password_hash($password, PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
                KnzSecurity::log($this->db, $actor['id'], 'user_created', $email);
                $messages[] = "Account created for $email\nTemporary password: $password\n\nShare it privately. It is shown only once and expires in " . KNZ_TEMP_PASSWORD_HOURS . " hours. They must choose their own password at first sign-in.";
                continue;
            }
            $this->db->prepare('UPDATE knz_users SET name = ?, email = ?, mobile = ?, role = ?, role_id = ?, active = ?, permissions = NULL WHERE id = ?')
                ->execute([$name, $email, array_key_exists('mobile', $u) ? $mobile : (string) ($existing['mobile'] ?? ''), $role, $dbRoleId, $active, $id]);
            KnzSecurity::log($this->db, $actor['id'], 'user_updated', $email);
            if ($reset !== null && $reset !== '' && $reset !== (string) $existing['reset_requested_at']) {
                if ($id === $actor['id']) {
                    throw new KnzForbidden('You cannot reset your own password here. Ask another Admin to reset it.');
                }
                $password = KnzSecurity::tempPassword();
                $this->db->prepare('UPDATE knz_users SET password_hash = ?, must_change_password = 1, reset_requested_at = ?, temp_password_at = ? WHERE id = ?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $reset, date('Y-m-d H:i:s'), $id]);
                KnzSecurity::log($this->db, $actor['id'], 'password_reset', $email);
                $messages[] = "Password reset for $email\nTemporary password: $password\n\nShare it privately. It is shown only once and expires in " . KNZ_TEMP_PASSWORD_HOURS . " hours. Their old password no longer works, and they must choose a new one at next sign-in.";
            }
        }
        $active = (int) $this->db->query("SELECT COUNT(*) FROM knz_users WHERE role = 'Admin' AND active = 1 FOR UPDATE")->fetchColumn();
        if ($active < 1) {
            throw new KnzForbidden('Keep at least one active Admin');
        }
        KnzAuth::forgetAccess();
        return $messages;
    }

    /**
     * An Admin sets another user's password directly (typed or generated), without email or link.
     * With $mustChange the password works once, for KNZ_TEMP_PASSWORD_HOURS, and the user then
     * chooses their own; otherwise it is their password until they change it. Either way every
     * session of that user ends (sessions are bound to the password hash).
     * Returns ['email' => ..., 'password' => generated password or null, 'mustChange' => bool].
     */
    public function adminSetPassword(string $id, string $password, bool $mustChange, array $actor): array
    {
        if (!KnzAuth::allows($actor, 'manageUsers')) {
            throw new KnzForbidden('Your role cannot manage users.');
        }
        if (!KnzSecurity::validId($id)) {
            throw new KnzInvalid('Invalid user.');
        }
        if ($id === $actor['id']) {
            throw new KnzForbidden('You cannot reset your own password here. Use Change password on the sign-in page.');
        }
        $q = $this->db->prepare('SELECT * FROM knz_users WHERE id = ?');
        $q->execute([$id]);
        $target = $q->fetch();
        if (!$target) {
            throw new KnzInvalid('This user no longer exists. Reload the page.');
        }
        if (!KnzAuth::isAdmin($actor)) {
            if ($target['role'] === 'Admin') {
                throw new KnzForbidden('Only a Super Admin can reset the password of a Super Admin.');
            }
            $targetDef = KnzAuth::role(KnzAuth::roleIdFor($target));
            if ($targetDef && !$this->withinActor($targetDef, $actor)) {
                throw new KnzForbidden('You cannot reset the password of a user whose role has more rights than your own.');
            }
        }
        $generated = null;
        if ($password === '') {
            do {
                $password = KnzSecurity::tempPassword();
            } while (KnzAuth::passwordProblem($password, (string) $target['email']) !== '');
            $generated = $password;
        }
        $problem = KnzAuth::passwordProblem($password, (string) $target['email']);
        if ($problem !== '') {
            throw new KnzInvalid(str_replace('your email name', 'their email name', $problem));
        }
        $now = date('Y-m-d H:i:s');
        $this->db->prepare('UPDATE knz_users SET password_hash = ?, must_change_password = ?, reset_requested_at = ?, temp_password_at = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $mustChange ? 1 : 0, gmdate('Y-m-d\TH:i:s\Z'), $mustChange ? $now : null, $id]);
        KnzSecurity::log($this->db, $actor['id'], $mustChange ? 'password_reset' : 'password_set', (string) $target['email']);
        return ['email' => (string) $target['email'], 'password' => $generated, 'mustChange' => $mustChange];
    }

    /* ---------- Installer ---------- */

    /** Insert the starter records shipped with the original app. */
    public function seed(array $seed, array $actor): void
    {
        foreach (self::SETTING_KEYS as $key) {
            if (isset($seed['settings'][$key])) {
                $this->putSetting('app.' . $key, (string) $seed['settings'][$key]);
            }
        }
        foreach ($seed['customers'] ?? [] as $c) {
            $this->saveCustomer($c, $actor);
        }
        foreach ($seed['products'] ?? [] as $p) {
            $this->saveProduct($p, $actor);
        }
        foreach ($seed['quotes'] ?? [] as $q) {
            $this->saveQuote($q, $actor);
        }
    }
}

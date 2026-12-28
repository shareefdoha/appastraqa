#!/usr/bin/env bash
# Read-only check of a deployed site: private files must not be served.
#   tests/check-deployment.sh https://quotes.example.com
# Sends plain GET requests only; safe to run against the live site.
set -uo pipefail
BASE="${1:-}"
[ -n "$BASE" ] || { echo "Usage: $0 https://your-domain[/folder]" >&2; exit 2; }
BASE="${BASE%/}"
fail=0
check() { # path, allowed status codes (space separated), description
  code="$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$BASE/$1")"
  case " $2 " in
    *" $code "*) echo "PASS  $code  /$1" ;;
    *) echo "FAIL  $code  /$1  ($3; expected $2)"; fail=1 ;;
  esac
}
for path in storage/config.php storage/installed.lock storage/schema.version storage/datasheets/ \
            app/bootstrap.php app/Auth.php app/Repository.php app/Security.php app/views/login.php \
            install/schema.sql install/seed.json README.md .gitignore .htaccess \
            .git/HEAD .git/config error_log tests/e2e.js tests/run.sh tests/db.php tests/package.json .github/workflows/tests.yml; do
  check "$path" "403 404" "private file is reachable"
done
check "assets/app.css" "200" "stylesheet missing"
check "assets/js/main.js" "200" "script missing"
check "login.php" "200" "sign-in page missing"
check "api/data.php" "401" "API should require sign-in"
check "api/datasheet.php" "401" "datasheet API should require sign-in"
check "api/save.php" "401 405" "save API should reject unauthenticated GET"
check "api/user-password.php" "401 405" "password API should reject unauthenticated GET"
check "install/" "302 403 404" "installer should be locked or removed"
headers="$(curl -s -D - -o /dev/null -m 20 "$BASE/login.php")"
echo "$headers" | grep -qiE '^x-frame-options:' && echo "PASS       X-Frame-Options header present" || { echo "FAIL       X-Frame-Options header missing"; fail=1; }
echo "$headers" | grep -qiE '^x-content-type-options:\s*nosniff' && echo "PASS       X-Content-Type-Options: nosniff present" || { echo "FAIL       X-Content-Type-Options: nosniff missing"; fail=1; }
case "$BASE" in
  https://*)
    plain="http://${BASE#https://}/login.php"
    code="$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$plain")"
    case "$code" in 301|302|307|308) echo "PASS  $code  http:// redirects to https://" ;; *) echo "FAIL  $code  http:// is not redirected to https:// (turn on Force HTTPS)"; fail=1 ;; esac
    curl -s -D - -o /dev/null -m 20 "$BASE/login.php" | grep -qiE '^set-cookie:.*secure' && echo "PASS       session cookie is Secure" || { echo "FAIL       session cookie is not marked Secure"; fail=1; }
    ;;
esac
[ "$fail" -eq 0 ] && echo "All deployment checks passed." || echo "Some checks FAILED."
exit "$fail"

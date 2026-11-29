#!/bin/bash
# Local check for the staff app: runs it against PHP's built-in server and
# exercises the whole API. Not part of the published site.
set -u
ROOT=/workspace/chats/f6042c98247ce4b1de8664a4
PHP=/tmp/php
PORT=8791
SITE=/tmp/stafftest

rm -rf "$SITE"; mkdir -p "$SITE"
cp -r "$ROOT/staff-web" "$SITE/staff"
rm -rf "$SITE/staff/data"
# A couple of published pages so page editing has something real to edit.
cp "$ROOT/files/foss-clone/index.html" "$SITE/index.html"
mkdir -p "$SITE/about"
cp "$ROOT/files/foss-clone/about/index.html" "$SITE/about/index.html"

cat > "$SITE/router.php" <<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/staff/api(/|$)#', $path)) {
    $_SERVER['SCRIPT_NAME'] = '/staff/api.php';
    require '/tmp/stafftest/staff/api.php';
    return true;
}
return false;
PHP

cd "$SITE" || exit 1
$PHP -S 127.0.0.1:$PORT router.php > "$SITE/server.log" 2>&1 &
SERVER_PID=$!
trap 'kill $SERVER_PID 2>/dev/null' EXIT
sleep 2

B="http://127.0.0.1:$PORT/staff/api"
O="Origin: http://127.0.0.1:$PORT"
J=(-c "$SITE/jar" -b "$SITE/jar")

p() {
  local label=$1; shift
  printf "%-26s " "$label"
  curl -s -m 10 -o "$SITE/out" -w "%{http_code} " "$@"
  head -c 150 "$SITE/out" | tr '\n' ' '
  echo
}

p "health" "$B/health"
p "index.html" "http://127.0.0.1:$PORT/staff/"
p "me (signed out)" "${J[@]}" "$B/me"
p "login owner (setup)" -X POST -H "$O" -H 'content-type: application/json' -d '{"email":"irishboiblu@gmail.com"}' "${J[@]}" "$B/auth/login"
p "set-password short" -X POST -H "$O" -H 'content-type: application/json' -d '{"email":"irishboiblu@gmail.com","password":"short"}' "${J[@]}" "$B/auth/set-password"
p "set-password" -X POST -H "$O" -H 'content-type: application/json' -d '{"email":"irishboiblu@gmail.com","password":"Aurora-Ozzie-2710"}' "${J[@]}" "$B/auth/set-password"
p "me (signed in)" "${J[@]}" "$B/me"
p "settings save" -X PUT -H "$O" -H 'content-type: application/json' -d '{"site.name":"Friends of the Stokes Shelter","footer.contact_email":"hello@foss.bluhuskyinc.com","email.api_key":"sk_test_1234"}' "${J[@]}" "$B/settings"
p "settings read" "${J[@]}" "$B/settings"
p "email provider gmail" -X PUT -H "$O" -H 'content-type: application/json' -d '{"email.provider":"gmail","email.from_address":"shelter@gmail.com","email.api_key":"abcd efgh ijkl mnop"}' "${J[@]}" "$B/settings"
p "provider kept" "${J[@]}" "$B/settings"
p "email test (gmail)" -X POST -H "$O" "${J[@]}" "$B/email/test"
p "staff list" "${J[@]}" "$B/staff"
p "invite editor" -X POST -H "$O" -H 'content-type: application/json' -d '{"email":"new.person@example.com","role":"editor"}' "${J[@]}" "$B/staff"
p "invite again (dup)" -X POST -H "$O" -H 'content-type: application/json' -d '{"email":"new.person@example.com","role":"editor"}' "${J[@]}" "$B/staff"
p "logo upload" -X POST -H "$O" -F "logo=@$ROOT/staff-web/logo-default.png" "${J[@]}" "$B/logo"
p "logo read" "${J[@]}" "$B/logo"
p "invite cancel" -X DELETE -H "$O" "$B/invites/new.person%40example.com" "${J[@]}"
p "audit (owner)" "${J[@]}" "$B/audit"
p "pages list" "${J[@]}" "$B/pages"
p "page read" "${J[@]}" "$B/page?path=/about/"
python3 - "$SITE" <<'PY2'
import json, pathlib, re, sys
site = pathlib.Path(sys.argv[1])
html = (site / "about/index.html").read_text()
edited = html.replace("</p>", " Cooked with love.</p>", 1)
(site / "edited.json").write_text(json.dumps({"path": "/about/", "html": '<!DOCTYPE html>' + edited[edited.index('<html'):] if "<html" in edited else edited}))
PY2
p "page save" -X POST -H "$O" -H 'content-type: application/json' --data-binary "@$SITE/edited.json" "${J[@]}" "$B/page"
echo -n "saved file contains edit: "; grep -c "Cooked with love" "$SITE/about/index.html"
echo -n "backup written: "; ls "$SITE/staff/data/page-backups"/*/*.html 2>/dev/null | wc -l
echo -n "editor leftovers removed: "; grep -c "contenteditable\|data-foss-edit" "$SITE/about/index.html"
p "page undo" -X POST -H "$O" -H 'content-type: application/json' -d '{"path":"/about/"}' "${J[@]}" "$B/page/undo"
echo -n "edit gone after undo: "; grep -c "Cooked with love" "$SITE/about/index.html"
p "page image upload" -X POST -H "$O" -F "image=@$ROOT/staff-web/logo-default.png" "${J[@]}" "$B/page/image"
echo -n "upload dir: "; ls "$SITE/assets/uploads" 2>/dev/null | wc -l
p "page save cross-site" -X POST -H 'Origin: https://evil.example' -H 'content-type: application/json' -d '{"path":"/about/","html":"x"}' "${J[@]}" "$B/page"
p "page path escape" -X POST -H "$O" -H 'content-type: application/json' -d '{"path":"../../etc/","html":"<html>x</html>"}' "${J[@]}" "$B/page"
p "cross-site refused" -X POST -H 'Origin: https://evil.example' -H 'content-type: application/json' -d '{"email":"x@y.z"}' "${J[@]}" "$B/auth/login"
p "logout" -X POST -H "$O" "${J[@]}" "$B/auth/logout"
p "me after logout" "${J[@]}" "$B/me"
p "wrong password" -X POST -H "$O" -H 'content-type: application/json' -d '{"email":"irishboiblu@gmail.com","password":"nope-nope-nope"}' "${J[@]}" "$B/auth/login"
p "login good" -X POST -H "$O" -H 'content-type: application/json' -d '{"email":"irishboiblu@gmail.com","password":"Aurora-Ozzie-2710"}' "${J[@]}" "$B/auth/login"
p "me again" "${J[@]}" "$B/me"
p "brevo provider" -X PUT -H "$O" -H 'content-type: application/json' -d '{"email.provider":"brevo","email.from_address":"shelter@example.com","email.api_key":"xkeysib-test"}' "${J[@]}" "$B/settings"
p "email test (brevo)" -X POST -H "$O" "${J[@]}" "$B/email/test"
p "manual provider" -X PUT -H "$O" -H 'content-type: application/json' -d '{"email.provider":"manual","email.from_address":"hello@foss.bluhuskyinc.com","email.api_key":"","email.smtp_host":"127.0.0.1","email.smtp_port":"1","email.smtp_security":"none","email.smtp_user":"hello@foss.bluhuskyinc.com","email.smtp_pass":"manual-secret-pass"}' "${J[@]}" "$B/settings"
p "email test (manual)" -X POST -H "$O" "${J[@]}" "$B/email/test"
echo -n "manual password hidden: "; curl -s "${J[@]}" "$B/settings" | grep -c 'manual-secret-pass'
echo -n "manual password saved: "; curl -s "${J[@]}" "$B/settings" | grep -o '"email.smtp_pass__set":[a-z]*'
p "manual ssl on 587" -X PUT -H "$O" -H 'content-type: application/json' -d '{"email.provider":"manual","email.smtp_security":"ssl","email.smtp_port":"587","email.smtp_host":"smtp.example.com","email.smtp_user":"hello@foss.bluhuskyinc.com","email.smtp_pass":"manual-secret-pass","email.from_address":"hello@foss.bluhuskyinc.com"}' "${J[@]}" "$B/settings"
echo -n "ssl port fixed to: "; curl -s "${J[@]}" "$B/settings" | grep -o '"email.smtp_port":"[0-9]*"'
p "manual starttls on 465" -X PUT -H "$O" -H 'content-type: application/json' -d '{"email.provider":"manual","email.smtp_security":"starttls","email.smtp_port":"465","email.smtp_host":"smtp.example.com","email.smtp_user":"hello@foss.bluhuskyinc.com","email.smtp_pass":"manual-secret-pass","email.from_address":"hello@foss.bluhuskyinc.com"}' "${J[@]}" "$B/settings"
echo -n "starttls port fixed to: "; curl -s "${J[@]}" "$B/settings" | grep -o '"email.smtp_port":"[0-9]*"'
p "manual ssl on 2525" -X PUT -H "$O" -H 'content-type: application/json' -d '{"email.provider":"manual","email.smtp_security":"ssl","email.smtp_port":"2525","email.smtp_host":"smtp.example.com","email.smtp_user":"hello@foss.bluhuskyinc.com","email.smtp_pass":"manual-secret-pass","email.from_address":"hello@foss.bluhuskyinc.com"}' "${J[@]}" "$B/settings"
echo -n "custom port kept: "; curl -s "${J[@]}" "$B/settings" | grep -o '"email.smtp_port":"[0-9]*"'
p "google settings" -X PUT -H "$O" -H 'content-type: application/json' -d '{"google.client_id":"abc.apps.googleusercontent.com","google.client_secret":"GOCSPX-test"}' "${J[@]}" "$B/settings"
echo -n "google secret hidden: "; curl -s "${J[@]}" "$B/settings" | grep -c 'GOCSPX-test'
printf "%-26s " "google start"; curl -s -m 10 -o /dev/null -D - "${J[@]}" "$B/auth/google/start" | tr -d '\r' | grep -iE '^(HTTP/|location:)' | tr '\n' ' '; echo
printf "%-26s " "google bad state"; curl -s -m 10 -o /dev/null -D - "${J[@]}" "$B/auth/google/callback?state=wrong&code=x" | tr -d '\r' | grep -i '^location:' | tr '\n' ' '; echo

echo "--- data files ---"
ls "$SITE/staff/data"
echo "--- first bytes of one store ---"
head -c 40 "$SITE/staff/data/invites.php"; echo
echo "--- php diagnostics ---"
grep -iE "error|warning|fatal|deprecated|notice" "$SITE/server.log" | grep -v "No syntax" | head -10
if grep -aqi "fatal error" "$SITE/out"; then
  echo "FAIL: a fatal error was returned by the app"
  exit 1
fi

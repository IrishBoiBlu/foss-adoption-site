#!/bin/bash
# Exercises staff-web/smtp.php against a throwaway SMTP server on localhost, so
# the mail conversation (auth, envelope, message framing) is checked without
# touching a real mailbox. Not part of the published site.
set -u
ROOT=/workspace/chats/f6042c98247ce4b1de8664a4
PHP=/tmp/php
PORT=2526
WORK=/tmp/smtptest

rm -rf "$WORK"; mkdir -p "$WORK"

cat > "$WORK/server.py" <<'PY'
import socket, sys, pathlib

port = int(sys.argv[1])
mode = sys.argv[2]
logfile = pathlib.Path(sys.argv[3])
log = []

def flush():
    logfile.write_text("\n".join(log), encoding="utf-8")

srv = socket.socket()
srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
srv.bind(("127.0.0.1", port))
srv.listen(1)
conn, _ = srv.accept()
reader = conn.makefile("rb")

def say(line):
    log.append("S: " + line)
    flush()
    conn.sendall((line + "\r\n").encode())

def read():
    raw = reader.readline()
    if raw == b"":
        return None  # the connection is gone, which is not the same as an empty line
    line = raw.decode(errors="replace").rstrip("\r\n")
    log.append("C: " + line)
    flush()
    return line

say("220 test.local ESMTP ready")
in_data = False
while True:
    line = read()
    if line is None:
        break
    if in_data:
        if line == ".":
            in_data = False
            say("250 2.0.0 queued")
        continue
    verb = (line.split(" ") or [""])[0].upper()
    if verb == "EHLO":
        say("250-test.local")
        say("250-AUTH LOGIN PLAIN")
        say("250 OK")
    elif verb == "AUTH":
        say("334 VXNlcm5hbWU6")
        read()
        say("334 UGFzc3dvcmQ6")
        read()
        if mode == "badauth":
            say("535 5.7.8 Username and Password not accepted.")
        else:
            say("235 2.7.0 Accepted")
    elif verb == "MAIL":
        say("250 2.1.0 Ok")
    elif verb == "RCPT":
        say("250 2.1.5 Ok")
    elif verb == "DATA":
        in_data = True
        say("354 End data with <CR><LF>.<CR><LF>")
    elif verb == "QUIT":
        say("221 2.0.0 Bye")
        break
    else:
        say("250 OK")
PY

cat > "$WORK/client.php" <<'PHP'
<?php
require '/workspace/chats/f6042c98247ce4b1de8664a4/staff-web/smtp.php';
$port = (int) $argv[1];
$pass = $argv[2] ?? 'abcd efgh ijkl mnop';
$security = $argv[3] ?? '';
$mail = [
    'host' => '127.0.0.1',
    'port' => $port,
    'tls' => false,
    'user' => 'shelter@example.com',
    'pass' => $pass,
    'from_name' => 'Friends of the Stokes Shelter',
    'from_address' => 'shelter@example.com',
    'reply_to' => 'hello@example.com',
    'to' => 'person@example.org',
    'subject' => 'Your sign-in code is 483920',
    'text' => "Line one.\n.dot line\nLast line.",
];
// A hand-typed server passes security instead of the older tls flag.
if ($security !== '') {
    $mail['security'] = $security;
}
$result = smtp_send($mail);
echo json_encode($result), "\n";
PHP

python3 "$WORK/server.py" "$PORT" ok "$WORK/log.txt" &
SERVER_PID=$!
sleep 1
echo -n "send ok: "
$PHP "$WORK/client.php" "$PORT"
wait $SERVER_PID 2>/dev/null
echo "--- explicit security=none (manual server) ---"
python3 "$WORK/server.py" $((PORT + 2)) ok "$WORK/log3.txt" &
SERVER_PID=$!
sleep 1
$PHP "$WORK/client.php" $((PORT + 2)) "abcd efgh ijkl mnop" none
grep -c '^S: 250 2.0.0 queued' "$WORK/log3.txt" | sed 's/^/queued replies: /'
wait $SERVER_PID 2>/dev/null
echo "--- conversation ---"
cat "$WORK/log.txt"
echo
echo "--- message body (decoded) ---"
grep -A3 '^C: \.$' "$WORK/log.txt" | head -5

echo "--- rejected app password ---"
python3 "$WORK/server.py" $((PORT + 1)) badauth "$WORK/log2.txt" &
SERVER_PID=$!
sleep 1
echo -n "send fails: "
$PHP "$WORK/client.php" $((PORT + 1)) "wrong-password"
wait $SERVER_PID 2>/dev/null
echo "done"

#!/usr/bin/env bash
# End-to-end checks against the Docker image: starts MySQL and the app, then exercises the security fixes over HTTP.
#
# Usage: test/e2e/docker-smoke.sh [image]   (default image: audiodidact:test)
# Set E2E_DB=sqlite to use the SQLite driver instead of a MySQL container.
set -uo pipefail

IMAGE="${1:-audiodidact:test}"
PORT="${E2E_PORT:-8080}"
BASE="http://localhost:${PORT}"
NET="audiodidact-e2e"
DB="audiodidact-e2e-db"
APP="audiodidact-e2e-app"
WORK="$(mktemp -d)"
FAILURES=0

PNG_B64="iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=="
PHP_B64="$(printf '<?php echo 6*7;' | base64)"

cleanup(){
	if [ "$FAILURES" -gt 0 ]; then
		echo "---- app logs ----"
		docker logs "$APP" 2>&1 | tail -n 50
	fi
	docker rm -f "$APP" "$DB" >/dev/null 2>&1
	docker network rm "$NET" >/dev/null 2>&1
	rm -rf "$WORK"
}
trap cleanup EXIT

pass(){ echo "PASS: $1"; }
fail(){ echo "FAIL: $1"; FAILURES=$((FAILURES + 1)); }

# status <expected-code> <description> <curl args...>
status(){
	local expected="$1" what="$2"; shift 2
	local code
	code="$(curl -s -o "$WORK/body" -w '%{http_code}' "$@")"
	if [ "$code" = "$expected" ]; then pass "$what ($code)"; else fail "$what: expected $expected, got $code"; fi
}
body_has(){ if grep -qF -- "$2" "$WORK/body"; then pass "$1"; else fail "$1: response did not contain: $2"; head -c 600 "$WORK/body"; echo; fi; }
body_lacks(){ if grep -qF -- "$2" "$WORK/body"; then fail "$1: response contained: $2"; else pass "$1"; fi; }
csrf(){ awk '$6 == "AD_CSRF" { print $7 }' "$1" | tail -n 1; }
in_app(){ docker exec "$APP" sh -c "$1"; }

docker network create "$NET" >/dev/null
if [ "${E2E_DB:-mysql}" = "sqlite" ]; then
	echo "Starting $IMAGE with SQLite"
	DB_ENV=(-e AD_DATABASE_DRIVER=sqlite -e AD_DATABASE_CONNECTION_STRING=sqlite:/tmp/audiodidact.sqlite)
else
	echo "Starting MySQL and $IMAGE"
	docker run -d --name "$DB" --network "$NET" -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=audiodidact mysql:8.4 >/dev/null
	for _ in $(seq 1 90); do
		docker exec "$DB" mysql -uroot -proot -e "SELECT 1" audiodidact >/dev/null 2>&1 && break
		sleep 2
	done
	DB_ENV=(-e AD_DATABASE_CONNECTION_STRING="mysql:host=$DB;dbname=audiodidact;charset=utf8mb4"
		-e AD_DATABASE_USER=root -e AD_DATABASE_PASSWORD=root)
fi
docker run -d --name "$APP" --network "$NET" -p "${PORT}:80" "${DB_ENV[@]}" -e AD_BASE_URL="$BASE/" \
	-e AD_EMAIL_ENABLED=false -e AD_FORCE_HTTPS=false "$IMAGE" >/dev/null
for _ in $(seq 1 60); do
	curl -s -o /dev/null "$BASE/faq" && break
	sleep 1
done

echo "== Pages and server configuration"
status 200 "home page loads" "$BASE/"
status 200 "FAQ page loads" "$BASE/faq"
in_app 'printf "<?php echo 6*7;" > /var/www/html/temp/evil.php; echo hi > /var/www/html/temp/notes.txt; echo db > /var/www/html/data.sqlite; echo db > /var/www/html/temp/data.sqlite3; echo db > /var/www/html/data.sqlite-mj1a2b3c4d'
status 403 "download folder is not listed" "$BASE/temp/"
status 403 "PHP in the download folder is not served" "$BASE/temp/evil.php"
body_lacks "PHP in the download folder does not run" "42"
# A folder that is allowed to serve everything still must not run PHP: php_flag engine off is inherited
in_app 'mkdir -p /var/www/html/temp/sub && echo "Require all granted" > /var/www/html/temp/sub/.htaccess && printf "<?php echo 6*7;" > /var/www/html/temp/sub/probe.php'
status 200 "PHP engine check file is reachable when allowed" "$BASE/temp/sub/probe.php"
body_has "PHP is switched off in the download folder (source is returned)" "<?php echo 6*7;"
in_app 'rm -rf /var/www/html/temp/sub'
status 403 "non-media files in the download folder are not served" "$BASE/temp/notes.txt"
status 403 "SQLite file in the download folder is not served" "$BASE/temp/data.sqlite3"
status 403 "SQLite database in the web root is not served" "$BASE/data.sqlite"
status 403 "SQLite super-journal in the web root is not served" "$BASE/data.sqlite-mj1a2b3c4d"
status 403 "composer.json is not served" "$BASE/composer.json"
status 403 "composer.lock is not served" "$BASE/composer.lock"
status 403 "vendor folder is not served" "$BASE/vendor/autoload.php"
status 403 "classes folder is not served" "$BASE/classes/User.php"
status 403 "views folder is not served" "$BASE/views/template.pug"
status 403 "public JS folder is not listed" "$BASE/public/js/"
status 200 "public JS is served" "$BASE/public/js/userFeed.js"

echo "== Sign up (mixed-case username becomes a lowercase webID)"
for who in Alice Bob; do
	jar="$WORK/$who.jar"
	curl -s -o /dev/null -c "$jar" -b "$jar" "$BASE/"
	lower="$(echo "$who" | tr 'A-Z' 'a-z')"
	status 200 "sign up $who" -c "$jar" -b "$jar" -H "Origin: $BASE" \
		--data-urlencode "uname=$who" --data-urlencode "passwd=${lower}-password" \
		--data-urlencode "email=${lower}@example.com" --data-urlencode "CSRF_TOKEN=$(csrf "$jar")" "$BASE/signup"
	body_has "sign up $who succeeded" "Sign up success!"
done
ALICE="$WORK/Alice.jar"
status 200 "profile is reachable with any capitalisation" "$BASE/user/ALICE/"
body_lacks "profile for ALICE exists" "Invalid User"
status 200 "own profile opens in edit mode" -b "$ALICE" "$BASE/user/alice/"
body_has "own profile opens in edit mode" 'id="privateFeed"'
body_has "private-feed switch sends the CSRF token" "prop('checked'), CSRF_TOKEN: \"$(csrf "$ALICE")\""

echo "== Links use the configured base URL, not the Host header"
status 200 "profile requested with a forged Host header" -H "Host: evil.example" "$BASE/user/alice/"
body_has "links use the configured base URL" "$BASE/user/alice/feed/"
body_lacks "forged Host header is not used" "evil.example"

echo "== Private feed is only readable by its owner"
status 200 "make Alice's feed private" -b "$ALICE" -c "$ALICE" -H "Origin: $BASE" \
	--data "name=privateFeed&value=true" --data-urlencode "CSRF_TOKEN=$(csrf "$ALICE")" "$BASE/updateUser.php"
body_has "privacy setting saved" '"success":true'
status 401 "private feed without credentials" "$BASE/user/alice/feed/"
status 401 "private feed with another user's valid credentials" -u "bob:bob-password" "$BASE/user/alice/feed/"
status 401 "private feed with a wrong password" -u "alice:nope" "$BASE/user/alice/feed/"
status 200 "private feed with the owner's username" -u "alice:alice-password" "$BASE/user/alice/feed/"
body_has "private feed returns RSS" "<rss"
status 200 "private feed with the owner's email" -u "alice@example.com:alice-password" "$BASE/user/alice/feed/"
status 200 "public feed needs no credentials" "$BASE/user/bob/feed/"

echo "== Manual upload album art"
if command -v ffmpeg >/dev/null 2>&1; then
	ffmpeg -nostdin -loglevel error -f lavfi -i sine=frequency=440:duration=2 -q:a 9 -y "$WORK/e2e.mp3"
else
	in_app 'ffmpeg -nostdin -loglevel error -f lavfi -i sine=frequency=440:duration=2 -q:a 9 -y /tmp/e2e.mp3'
	docker cp "$APP:/tmp/e2e.mp3" "$WORK/e2e.mp3" >/dev/null
fi
# upload <art> <description> [file] [filename]
upload(){
	curl -s -o "$WORK/body" -b "$ALICE" -H "Origin: $BASE" -F "yt=@${3:-$WORK/e2e.mp3};type=audio/mpeg;filename=${4:-e2e.mp3}" \
		--form-string "art=$1" --form-string "title=Test <b>title</b>" --form-string "author=Tester" \
		--form-string "description=$2" --form-string "audvid=0" --form-string "CSRF_TOKEN=$(csrf "$ALICE")" \
		"$BASE/upload.php"
}
upload "data:image/php;base64,$PHP_B64" "x"
body_has "PHP disguised as album art is rejected" "Album art must be a JPEG or PNG image."
for art in "../config.yml" "/etc/passwd" "file:///etc/passwd" "php://filter/convert.base64-encode/resource=index.php" \
	"http://127.0.0.1/" "http://169.254.169.254/latest/meta-data/" "http://$DB:3306/"; do
	upload "$art" "x"
	body_has "album art URL $art is rejected" "Album art must be an image file or a public http or https URL."
done
if in_app 'ls /var/www/html/temp/' | grep -qE '^[0-9a-f]{64}\.'; then
	fail "rejected uploads left no files behind"; in_app 'ls -la /var/www/html/temp/'
else
	pass "rejected uploads left no files behind"
fi

XSS='Links: http://a.b/?"onmouseover="alert(document.domain)" and <script>alert(1)</script>'
upload 'data:image/$(touch /tmp/pwned-art);base64,'"$PNG_B64" "$XSS"
body_has "upload with a valid PNG is accepted" '"error":false'
body_lacks "upload finishes processing without an error" '"stage":-1'
if in_app 'test -e /tmp/pwned-art'; then fail "shell syntax in the art MIME type did not run"; else pass "shell syntax in the art MIME type did not run"; fi
HASH="$(sha256sum "$WORK/e2e.mp3" | cut -c1-64)"
status 200 "uploaded audio is served" "$BASE/temp/$HASH.mp3"
status 200 "album art saved with its real type (.png)" "$BASE/temp/$HASH.png"
status 200 "profile with the uploaded episode" -b "$ALICE" "$BASE/user/alice/"
body_has "episode is listed" "Test &lt;b&gt;title&lt;/b&gt;"
body_has "script in a description is escaped" "&lt;script&gt;alert(1)&lt;/script&gt;"
body_lacks "script in a description does not run" "<script>alert(1)"
body_lacks "a link cannot break out of its href" '"onmouseover'
echo "== Upload with an uppercase extension"
if command -v ffmpeg >/dev/null 2>&1; then
	ffmpeg -nostdin -loglevel error -f lavfi -i sine=frequency=660:duration=2 -q:a 9 -y "$WORK/upper.mp3"
else
	in_app 'ffmpeg -nostdin -loglevel error -f lavfi -i sine=frequency=660:duration=2 -q:a 9 -y /tmp/upper.mp3'
	docker cp "$APP:/tmp/upper.mp3" "$WORK/upper.mp3" >/dev/null
fi
upload "data:image/png;base64,$PNG_B64" "Uppercase upload" "$WORK/upper.mp3" "Song.MP3"
body_has "Song.MP3 is accepted" '"error":false'
body_lacks "Song.MP3 finishes processing without an error" '"stage":-1'
UPPER_HASH="$(sha256sum "$WORK/upper.mp3" | cut -c1-64)"

status 200 "owner can read the feed with the episode" -u "alice:alice-password" "$BASE/user/alice/feed/"
body_has "feed lists the Song.MP3 episode" "$UPPER_HASH.mp3"
body_has "feed lists the episode" "$HASH.mp3"
body_lacks "feed description is escaped" "<script>alert(1)"

echo "== URL-based adds"
status 200 "add a YouTube URL carrying shell syntax" -b "$ALICE" -H "Origin: $BASE" -G \
	--data-urlencode 'yt=https://www.youtube.com/watch?v=$(touch /tmp/pwned-yt)' \
	--data-urlencode "CSRF_TOKEN=$(csrf "$ALICE")" "$BASE/yt.php"
body_has "URL without a real video ID is rejected" "Could not find a YouTube video ID in that URL."
if in_app 'test -e /tmp/pwned-yt'; then fail "shell syntax in a YouTube URL did not run"; else pass "shell syntax in a YouTube URL did not run"; fi
status 200 "add a look-alike host" -b "$ALICE" -H "Origin: $BASE" -G \
	--data-urlencode 'yt=https://youtube.com.evil.example/watch?v=0cJqiO_Q0KA' \
	--data-urlencode "CSRF_TOKEN=$(csrf "$ALICE")" "$BASE/yt.php"
body_has "look-alike host is not treated as YouTube" "Could not find a class to download from that URL."

echo
if [ "$FAILURES" -gt 0 ]; then
	echo "$FAILURES check(s) failed"
	exit 1
fi
echo "All end-to-end checks passed"

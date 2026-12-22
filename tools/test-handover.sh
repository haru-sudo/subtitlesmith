#!/bin/bash
# 動画編集ツールへの受け渡し（src/VideoEditorLink.php, src/Controllers/VideoEditorController.php）を確かめる。
#   必要なもの: php（pdo_sqlite）, ffmpeg, curl
#   使い方: bash tools/test-handover.sh
# アプリを一時フォルダに写し、サンプルの動画と字幕で起動して確かめる。リポジトリの config や storage には触らない。
set -euo pipefail
cd "$(dirname "$0")/.."
TMP=$(mktemp -d); PORT=${TEST_PORT:-8097}; APP="$TMP/app"; EDITOR=https://editor.example.com
trap 'kill "${PID:-0}" 2>/dev/null || true; rm -rf "$TMP"' EXIT
mkdir -p "$APP" "$TMP/storage/videos" "$TMP/storage/thumbs" "$TMP/logs"
cp -r index.php schema.sql src templates assets config tools "$APP/"
cp -r deploy "$APP/deploy"; rm -f "$APP/config/config.php"
ffmpeg -loglevel error -y -f lavfi -i testsrc2=s=854x480:d=24:r=25 -f lavfi -i "sine=f=300:d=24" -c:v libx264 -preset ultrafast -c:a aac "$TMP/storage/videos/demo1.mp4"
cp "$TMP/storage/videos/demo1.mp4" "$TMP/storage/videos/demo2.mp4"
HASH=$(php -r 'echo password_hash("pw", PASSWORD_DEFAULT);')
( cd "$APP" && php -r '
$c = require "config/config.example.php";
$c["base_path"] = "/subs"; $c["storage_dir"] = $argv[1] . "/storage"; $c["log_dir"] = $argv[1] . "/logs"; $c["db_path"] = $argv[1] . "/storage/app.sqlite";
$c["password_users"] = [["email" => "a@example.com", "name" => "A", "password_hash" => $argv[2]]];
file_put_contents("config/config.php", "<?php\nreturn " . var_export($c, true) . ";\n");' "$TMP" "$HASH" && php tools/demo/seed.php )
( cd "$APP" && exec php -d session.save_path="$TMP" -S 127.0.0.1:$PORT index.php >"$TMP/server.log" 2>&1 ) & PID=$!
sleep 1
URL="http://127.0.0.1:$PORT/subs"; JAR="$TMP/jar"; FAILED=0
ok() { if [ "$2" = "$3" ]; then echo "OK   $1"; else echo "FAIL $1: expected '$3', got '$2'"; FAILED=1; fi; }
has() { if grep -qi -- "$3" <<<"$2"; then echo "OK   $1"; else echo "FAIL $1: no '$3'"; FAILED=1; fi; }
hasnt() { if grep -qi -- "$3" <<<"$2"; then echo "FAIL $1: '$3' is there"; FAILED=1; else echo "OK   $1"; fi; }

ok "ログインしていないと受け渡しを作れない" "$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$URL/videos/1/open-in-editor")" "302 $URL/login"
curl -s -o /dev/null -c "$JAR" -H "Origin: http://127.0.0.1:$PORT" --data-urlencode email=a@example.com --data-urlencode password=pw "$URL/login"
page=$(curl -s -b "$JAR" "$URL/videos/1"); has "編集画面が開く" "$page" vttDlBtn; hasnt "アドレスが空ならボタンを出さない" "$page" 'id="openInEditorBtn"'
ok "アドレスが空なら開かない" "$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$URL/videos/1/open-in-editor")" 409
save() { curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" -H "Origin: http://127.0.0.1:$PORT" --data-urlencode "video_editor_url=$1" "$URL/settings"; }
has "使えないアドレスは断る" "$(save 'javascript:alert(1)')" editor_url_error
hasnt "アドレスを保存する" "$(save "$EDITOR/openreelvideo/")" editor_url_error
has "ボタンが出る" "$(curl -s -b "$JAR" "$URL/videos/1")" 'id="openInEditorBtn"'
to=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" "$URL/videos/1/open-in-editor?lang=ja")
has "編集ツールへ移る" "$to" "^$EDITOR/openreelvideo/#/import?from="
from=$(php -r 'echo rawurldecode(explode("from=", $argv[1], 2)[1]);' "$to")
has "受け渡しの番地がこのアプリを指す" "$from" "^$URL/handover/"
info=$(curl -s -D "$TMP/h" -H "Origin: $EDITOR" "$from"); head=$(tr -d '\r' <"$TMP/h")
has "編集ツールのサイトから読める" "$head" "Access-Control-Allow-Origin: $EDITOR"; hasnt "Cookie を配らない" "$head" Set-Cookie
hasnt "別のサイトからは読めない" "$(curl -s -D - -o /dev/null -H 'Origin: https://other.example.com' "$from")" Allow-Origin
ok "字幕の中身" "$(php -r '$d=json_decode($argv[1],true); echo $d["format"],"|",$d["title"],"|",$d["language"],"|",count($d["cues"]),"|",$d["cues"][0]["start"],"-",$d["cues"][0]["end"],"|",str_contains($d["cues"][3]["text"],"\n")?"2行":"1行","|",$d["video"]["name"],"|",$d["cues"][0]["until"]>=$d["cues"][0]["end"]?"ok":"ng";' "$info")" "subtitlesmith-handover|クラウド設定ガイド 第1回|ja|8|0-2.8|2行|クラウド設定ガイド 第1回.mp4|ok"
size=$(stat -c %s "$TMP/storage/videos/demo1.mp4")
ok "動画の大きさ" "$(php -r 'echo json_decode($argv[1],true)["video"]["size"];' "$info")" "$size"
curl -s -H "Origin: $EDITOR" -H "Range: bytes=0-99999" "$from/video" >"$TMP/got"; curl -s -D "$TMP/h" -H "Origin: $EDITOR" -H "Range: bytes=100000-$((size-1))" "$from/video" >>"$TMP/got"
ok "分けて取った動画が元と同じ" "$(cmp "$TMP/got" "$TMP/storage/videos/demo1.mp4" && echo same)" same
has "範囲を伝える" "$(tr -d '\r' <"$TMP/h")" "Content-Range: bytes 100000-$((size-1))/$size"
has "Range の事前確認に答える" "$(curl -s -D - -o /dev/null -X OPTIONS -H "Origin: $EDITOR" -H 'Access-Control-Request-Headers: range' "$from/video")" 'Access-Control-Allow-Headers: Range'
t=${from##*/}; body=${t%.*}; sig=${t#*.}
ok "書き換えた券は使えない" "$(curl -s -o /dev/null -w '%{http_code}' "$URL/handover/$(php -r '$d=json_decode(base64_decode(strtr($argv[1],"-_","+/")),true);$d["v"]=2;echo rtrim(strtr(base64_encode(json_encode($d)),"+/","-_"),"=");' "$body").$sig/video")" 403
old=$(cd "$APP" && php -r 'require "src/bootstrap.php"; echo App\VideoEditorLink::issue(1, "ja", time() - App\VideoEditorLink::LIFETIME - 5);')
ok "期限切れの券は使えない" "$(curl -s "$URL/handover/$old" | php -r 'echo json_decode(stream_get_contents(STDIN),true)["error"];')" expired
ok "中国語の字幕も渡せる" "$(curl -s "$(php -r 'echo rawurldecode(explode("from=", $argv[1], 2)[1]);' "$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JAR" "$URL/videos/1/open-in-editor?lang=zh-Hans")")" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["language"],mb_substr($d["cues"][0]["text"],0,2);')" zh-Hans欢迎
if [ -n "${SHOW_LOG:-}" ]; then cat "$TMP/server.log"; cat "$TMP"/logs/*; fi
exit $FAILED

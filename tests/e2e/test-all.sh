#!/bin/zsh
# End-to-end test of asyncassembly: fresh Nextcloud 35.0.3 (FPM + Redis + nginx) behind a 3 s proxy ("Cloudflare"),
# driven by nextcloudcmd from the installed desktop client. Prints PASS/FAIL per case. Tears everything down at the end.
set -u
T=${0:A:h}; NC=/Applications/Nextcloud.app/Contents/MacOS/nextcloudcmd; L=$T/async; R=/var/www/html/data/admin/files/async
fails=0
srv() { docker exec nctest-app-1 sh -c "$1"; }
occ() { docker exec -u www-data nctest-app-1 php occ "$@"; }
sync() { $NC --confdir $T/conf-$2 --non-interactive -u admin -p test-pass-123 --max-sync-retries 1 --path /$2 $T/$2 http://localhost:8088 > $T/$1.log 2>&1; }
check() { if eval "$2"; then echo "PASS  $1"; else echo "FAIL  $1"; fails=$((fails+1)); fi; }
same() { [[ "$(shasum -a1 $L/$1 | cut -c1-40)" == "$(srv "sha1sum $R/$1" | cut -c1-40)" ]]; }
polls() { grep -c 'asyncassembly/status' $T/$1.log; }
puts() { grep -c '"PUT"' $T/$1.log; }
mkbig() { mkfile $2 $L/$1; head -c 50000000 /dev/urandom | dd of=$L/$1 conv=notrunc 2>/dev/null; }

command -v orb >/dev/null && orb start >/dev/null 2>&1
cd $T && docker compose -p nctest down -v >/dev/null 2>&1; rm -rf $T/base $T/async $T/conf-* $T/*.log
docker compose -p nctest up -d >/dev/null 2>&1
for i in {1..60}; do curl -s http://localhost:8088/status.php | grep -q '"installed":true' && break; sleep 5; done
for d in base async; do curl -s -o /dev/null -u admin:test-pass-123 -X MKCOL http://localhost:8088/remote.php/dav/files/admin/$d; done
mkdir -p $T/base $L

# 0: baseline without the app reproduces the bug (504 on the final MOVE)
mkfile 4g $T/base/b.bin; sync base0 base
check "baseline: app off -> MOVE times out (bug reproduced)" "grep -q 'uploads/admin/[0-9]*/.file - server replied: Gateway Time-out' $T/base0.log"
until ! srv "ls /var/www/html/data/admin/files/base/" | grep -q part; do sleep 2; done

occ app:enable asyncassembly >/dev/null
# A: new large file
mkbig a.bin 4g; sync A async
check "A: 4 GB new file via 202 + polling, identical on server" "(( \$(polls A) > 0 )) && same a.bin"
# B: no-op resync
sync B async
check "B: resync uploads nothing, mtime kept" "(( \$(puts B) == 0 )) && [[ \$(stat -f %m $L/a.bin) == \$(srv 'stat -c %Y $R/a.bin') ]]"
# C: overwrite keeps fileId, makes a version
head -c 50000000 /dev/urandom | dd of=$L/a.bin conv=notrunc 2>/dev/null; sync C async
fid() { grep -o 'fileId[^,]*' $T/$1.log | grep -v '""' | tail -1; }
check "C: overwrite via polling, identical, same fileId, old version kept" "(( \$(polls C) > 0 )) && same a.bin && [[ -n \$(fid A) && \$(fid A) == \$(fid C) ]] && srv 'ls /var/www/html/data/admin/files_versions/async/' | grep -q a.bin.v"
# D: small file untouched path
mkfile 300m $L/small.bin; sync D async
check "D: 300 MB file uses normal path (no polling), identical" "(( \$(polls D) == 0 )) && same small.bin"
# E: client killed while polling, then restarted
mkbig e.bin 4g
$NC --confdir $T/conf-async --non-interactive -u admin -p test-pass-123 --max-sync-retries 1 --path /async $L http://localhost:8088 > $T/E1.log 2>&1 &
pid=$!; until grep -q "networkjob.poll" $T/E1.log 2>/dev/null; do sleep 0.5; done; kill -9 $pid; sleep 1; sync E2 async
check "E: killed mid-poll, restart resumes polling without re-upload, identical" "(( \$(puts E2) == 0 )) && (( \$(polls E2) > 0 )) && same e.bin"
# F: server cannot write target -> clean error, then recovery
mkbig f.bin 2g; srv "chmod 555 $R"; sync F1 async; srv "chmod 755 $R"
check "F1: unwritable target -> poll reports error with message, no partial file" "grep -q 'status.:.error' $T/F1.log && grep -q 'could not assemble\|Permission\|Forbidden\|not' $T/F1.log && ! srv 'ls $R' | grep -q 'f.bin'"
for i in {1..8}; do sleep 30; sync F2 async; srv "test -f $R/f.bin" && break; done
check "F2: retry after fix succeeds, identical" "same f.bin"
# G: server log clean of our warnings
check "G: no 'headers already sent' warnings in nextcloud.log" "! srv 'grep -q \"Cannot modify header\" /var/www/html/data/nextcloud.log'"
check "G: assembly failure logged only for the F1 case" "[[ \$(srv 'grep -c \"Async chunk assembly failed\" /var/www/html/data/nextcloud.log') == 1 ]]"

# --- protocol-level cases with curl (desktop user agent), 4 GB in four 1 GB chunks ---
UA='Mozilla/5.0 (Macintosh) mirall/35.0.5git (build 43307) (Nextcloud, osx)'; U=http://localhost:8088; AU=admin:test-pass-123
mkbig h.bin 4g; split -b 1073741824 $L/h.bin $T/chunk.
chunks() { curl -s -o /dev/null -u $AU -A "$UA" -X MKCOL $U/remote.php/dav/uploads/admin/$1; i=1; for c in $T/chunk.*; do curl -s -o /dev/null -u $AU -A "$UA" -T $c $U/remote.php/dav/uploads/admin/$1/$(printf %05d $i); i=$((i+1)); done; }
move() { curl -s -D - -o /dev/null -u $AU -A "$UA" -X MOVE -H "Destination: $U/remote.php/dav/files/admin/async/$2" -H "OC-Total-Length: 4294967296" $U/remote.php/dav/uploads/admin/$1/.file | tr -d '\r'; }
poll() { curl -s -u ${2:-$AU} $U/apps/asyncassembly/status/$1; }
waitdone() { for i in {1..120}; do r=$(poll $1); [[ $r != *started* ]] && break; sleep 1; done; echo $r; }
chunks 7001
jobraw() { docker exec -u www-data nctest-app-1 php -r '$d=new PDO("sqlite:/var/www/html/data/nextcloud.db"); $s=$d->prepare("select configvalue from oc_preferences where userid=? and appid=? and configkey=?"); $s->execute(["admin","asyncassembly","job_'$1'"]); echo $s->fetchColumn() ?: "";'; }
lockstate() { docker exec -u www-data nctest-app-1 php -r '$p=sys_get_temp_dir()."/asyncassembly-".md5("admin/'$1'").".lock"; if (!is_file($p)) { echo "missing"; exit; } $f=fopen($p,"r"); echo flock($f, LOCK_SH|LOCK_NB) ? "free" : "held";'; }
# FPM workers are not inspectable via /proc in Docker, so "kill the worker" kills every pool worker (like an FPM crash)
killworkers() { docker exec nctest-app-1 php -r 'foreach (glob("/proc/[0-9]*/cmdline") as $c) { if (str_starts_with((string)@file_get_contents($c), "php-fpm: pool")) { posix_kill((int)basename(dirname($c)), 9); echo "k"; } }'; }
move2() { curl -s -o /dev/null -w '%{http_code}\n' -u $AU -A "$UA" -X MOVE -H "Destination: $U/remote.php/dav/files/admin/async/$2" -H "OC-Total-Length: ${3:-4294967296}" $U/remote.php/dav/uploads/admin/$1/.file; }
# two MOVEs at the same instant: one assembles, the other gets the poll URL or 423, never a second assembly
move2 7001 h.bin > $T/mA & move2 7001 h.bin > $T/mB & wait
state1=$(lockstate 7001)
t0=$(date +%s); m2=$(move 7001 h.bin); t1=$(date +%s)
other=$(move2 7001 other.bin)
webmove=$(curl -s -o /dev/null -w '%{http_code}' -u $AU -X MOVE -H "Destination: $U/remote.php/dav/files/admin/async/h.bin" -H "OC-Total-Length: 4294967296" $U/remote.php/dav/uploads/admin/7001/.file)
del=$(curl -s -o /dev/null -w '%{http_code}' -u $AU -A "$UA" -X DELETE $U/remote.php/dav/uploads/admin/7001)
put=$(curl -s -o /dev/null -w '%{http_code}' -u $AU -A "$UA" -X PUT --data-binary x $U/remote.php/dav/uploads/admin/7001/00001)
docker exec nctest-redis-1 redis-cli FLUSHALL >/dev/null
check "H1: simultaneous MOVEs -> at least one 202, the other 202 or 423, an assembly holds the upload lock" "[[ \$(cat $T/mA $T/mB | grep -c 202) -ge 1 && \$(cat $T/mA $T/mB | grep -vc '202\\|423') == 0 && \$state1 == held ]]"
check "H2: repeated MOVE while assembling -> same poll URL at once" "[[ \$m2 == *'HTTP/1.1 202'* && \$m2 == *'OC-JobStatus-Location: /apps/asyncassembly/status/7001'* ]] && (( t1 - t0 <= 2 ))"
check "H3: MOVE of the same upload to another name, or from a non-desktop client, while assembling -> 423" "[[ \$other == 423 && \$webmove == 423 ]]"
check "H4: DELETE of the upload folder / chunk PUT while assembling -> 423" "[[ \$del == 423 && \$put == 423 ]]"
r=$(waitdone 7001)
check "H5: job survives a Redis wipe and finishes, file identical, one assembly logged" "[[ \$r == *finished* ]] && same h.bin && ! srv 'grep \"Async chunk assembly failed\" /var/www/html/data/nextcloud.log | grep -q 7001'"
check "J: another user cannot read the job (404)" "docker exec -e OC_PASS=bob-pass-12345 -u www-data nctest-app-1 php occ user:add --password-from-env bob >/dev/null 2>&1; [[ \$(curl -s -o /dev/null -w '%{http_code}' -u bob:bob-pass-12345 $U/apps/asyncassembly/status/7001) == 404 ]]"
# I: worker killed mid-assembly -> kernel drops the lock, poll reports interrupted, nothing published; retry works
chunks 7002; m3=$(move 7002 i.bin); sleep 2
st=$(lockstate 7002); kills=$(killworkers)
r=$(waitdone 7002)
check "I1: killed worker -> poll says interrupted (no endless polling), no file published" "[[ \$st == held && -n \$kills && \$r == *interrupted* ]] && ! srv 'test -f $R/i.bin'"
# Nextcloud's own .upload.part lock from the dead worker lingers until filelocking.ttl; clear it like the TTL would
docker exec nctest-redis-1 redis-cli FLUSHALL >/dev/null
m4=$(move 7002 i.bin); r=$(waitdone 7002)
check "I2: retry after the kill reassembles from the kept chunks, identical" "[[ \$m4 == *'HTTP/1.1 202'* && \$r == *finished* ]] && [[ \$(srv 'sha1sum $R/i.bin' | cut -c1-40) == \$(shasum -a1 $L/h.bin | cut -c1-40) ]]"

# K: chunk sizes don't add up -> synchronous 400 on the MOVE (no 202), as the client expects
chunks 7003; rm -f $T/chunk.*
k=$(curl -s -o /dev/null -w '%{http_code}' -u $AU -A "$UA" -X MOVE -H "Destination: $U/remote.php/dav/files/admin/async/k.bin" -H "OC-Total-Length: 5000000000" $U/remote.php/dav/uploads/admin/7003/.file)
check "K: size mismatch -> synchronous 400, no job created" "[[ \$k == 400 ]] && [[ -z \$(jobraw 7003) ]]"
# L: the client deletes stale chunks of a resumed upload in parallel; with a lock file present, none may get 423
dl() { curl -s -o /dev/null -w '%{http_code}\n' -u $AU -A "$UA" -X DELETE $U/remote.php/dav/uploads/admin/7003/$1; }
for c in 00002 00003 00004; do dl $c > $T/dl.$c & done; wait
check "L: parallel chunk DELETEs on an upload with a lock file -> all succeed" "[[ \$(cat $T/dl.0000* | grep -c 204) == 3 ]]"

echo; echo "failures: $fails"
docker compose -p nctest down -v >/dev/null 2>&1; rm -rf $T/base $T/async

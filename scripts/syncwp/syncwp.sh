#!/usr/bin/env bash
# syncwp.sh — bidirectional ADDITIVE content reconciliation between
#   ris.mk (new_word VM, via ssh ris.mk -> jovan@192.168.122.240)
#   and nerezi.ris.mk (asusP5B docker),
#   plus one-way LOOK sync (ris.mk -> nerezi: theme files, customizer, menus,
#   widgets) and uploads file sync. Idempotent: re-run any time, no arguments.
#
# Rules: never deletes/edits existing content on either side; inserts what is
# missing (guard: same exact post_date OR same slug OR same attached file).
# Authors by login, terms by name (created when missing), dates preserved.
# Media: uploads synced both ways (ris.mk wins on byte conflicts), themes
# copied ris.mk -> nerezi. Yoast indexable backfill kicked off at the end.
set -uo pipefail

SKIP_FILES=0; SKIP_LOOK=0
for a in "$@"; do [[ $a == --skip-files ]] && SKIP_FILES=1; [[ $a == --skip-look ]] && SKIP_LOOK=1; done

command -v ssh >/dev/null || { echo "syncwp must run on the machine with ssh access to both hosts"; exit 1; }
mkdir -p /tmp/opencode/tempfiles
RUN=$(mktemp -d /tmp/opencode/tempfiles/syncwp.XXXXXX)
LOG="$RUN/run.log"
exec > >(tee -a "$LOG") 2>&1
echo "== syncwp $(date -Is) run dir $RUN =="

WP_SCRIPTS="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SSH_A="ssh -o BatchMode=yes -o ClearAllForwardings=yes -o ServerAliveInterval=10 -o ServerAliveCountMax=6 -o ConnectTimeout=15"
NER_WP="docker exec -u www-data wordpress_web-server_1 php /var/tmp/wp-cli.phar --allow-root --skip-plugins --skip-themes --path=/var/www/html"
RIS_WP="sudo -u www-data php8.3 /var/tmp/wp-cli.phar --allow-root --skip-plugins --skip-themes --path=/var/www/html/wordpress"

# helper: run string on kozle's VM (new_word)
ris_vm() { $SSH_A ris.mk "ssh -o BatchMode=yes -o ServerAliveInterval=10 -o ServerAliveCountMax=6 -o ConnectTimeout=15 jovan@192.168.122.240 $(printf '%q' "$1")"; }

# ---------- 0. deploy scripts ----------
echo "-- deploy scripts"
$SSH_A asusP5B 'mkdir -p /tmp/syncwp && echo ner-dir-ok'
scp -q -o BatchMode=yes -o ClearAllForwardings=yes \
  "$WP_SCRIPTS"/export-side.php "$WP_SCRIPTS"/insert-side.php \
  "$WP_SCRIPTS"/look-export.php "$WP_SCRIPTS"/look-import.php asusP5B:/tmp/syncwp/ 2>/dev/null
$SSH_A asusP5B "docker cp /tmp/syncwp/export-side.php wordpress_web-server_1:/tmp/ >/dev/null &&
 docker cp /tmp/syncwp/insert-side.php wordpress_web-server_1:/tmp/ >/dev/null &&
 docker cp /tmp/syncwp/look-import.php wordpress_web-server_1:/tmp/ >/dev/null &&
 echo ner-deployed"
mkdir -p /tmp/syncwp-relay
scp -q -o BatchMode=yes -o ClearAllForwardings=yes \
  "$WP_SCRIPTS"/export-side.php "$WP_SCRIPTS"/insert-side.php \
  "$WP_SCRIPTS"/look-export.php "$WP_SCRIPTS"/look-import.php ris.mk:/tmp/ 2>/dev/null
$SSH_A ris.mk 'mkdir -p /tmp/syncwp && chmod 755 /tmp/syncwp && mv /tmp/export-side.php /tmp/insert-side.php /tmp/look-export.php /tmp/look-import.php /tmp/syncwp/ &&
 ssh -o BatchMode=yes -o ServerAliveInterval=10 -o ServerAliveCountMax=6 -o ConnectTimeout=15 jovan@192.168.122.240 "mkdir -p /tmp/syncwp && chmod 755 /tmp/syncwp" &&
 scp -o BatchMode=yes -q /tmp/syncwp/*.php jovan@192.168.122.240:/tmp/syncwp/ &&
 ssh -o BatchMode=yes -o ServerAliveInterval=10 -o ServerAliveCountMax=6 -o ConnectTimeout=15 jovan@192.168.122.240 "test -f /tmp/syncwp/insert-side.php && sudo -u www-data test -r /tmp/syncwp/insert-side.php" && echo ris-deployed'

# ---------- 1. inventories (guid carries uploads path — no raw SQL needed) ----------
echo "-- inventories"
$SSH_A asusP5B "$NER_WP post list --post_type=post --post_status=publish --number=20000 --format=csv --fields=ID,post_date,post_name" 2>/dev/null | grep -v '^\s*$' > "$RUN/ner_posts.csv" || true
$SSH_A asusP5B "$NER_WP post list --post_type=page --post_status=publish --number=1000 --format=csv --fields=ID,post_date,post_name" 2>/dev/null | grep -v '^\s*$' > "$RUN/ner_pages.csv" || true
ris_vm "$RIS_WP post list --post_type=post --post_status=publish --number=20000 --format=csv --fields=ID,post_date,post_name" 2>/dev/null | grep -v '^\s*$' > "$RUN/ris_posts.csv" || true
ris_vm "$RIS_WP post list --post_type=page --post_status=publish --number=1000 --format=csv --fields=ID,post_date,post_name" 2>/dev/null | grep -v '^\s*$' > "$RUN/ris_pages.csv" || true
$SSH_A asusP5B "$NER_WP post list --post_type=attachment --post_status=inherit --number=100000 --format=csv --fields=ID,guid" 2>/dev/null | grep -v '^\s*$' > "$RUN/ner_att.csv" || true
ris_vm "$RIS_WP post list --post_type=attachment --post_status=inherit --number=100000 --format=csv --fields=ID,guid" 2>/dev/null | grep -v '^\s*$' > "$RUN/ris_att.csv" || true
wc -l "$RUN"/*.csv

# ---------- 2. diff ----------
python3 - "$RUN" <<'PY'
import csv, sys, os
run = sys.argv[1]
def load(p):
    out = []
    fp = os.path.join(run, p)
    if not os.path.exists(fp):
        return out
    with open(fp, newline='', encoding='utf-8') as f:
        for row in csv.DictReader(l for l in f if l.strip()):
            if row.get('ID', '').isdigit():
                out.append(row)
    return out
def att_ids(p):
    return [x['ID'] for x in load(p)]
ner = load('ner_posts.csv') + load('ner_pages.csv')
ris = load('ris_posts.csv') + load('ris_pages.csv')
def missing(src, dst):
    dd = {x['post_date'] for x in dst}; ns = {x['post_name'] for x in dst}
    return [x for x in src if x['post_date'] not in dd and x['post_name'] not in ns]
m_ris2ner = missing(ris, ner)
m_ner2ris = missing(ner, ris)
def openw(p, ids):
    with open(os.path.join(run, p), 'w') as f:
        f.write('\n'.join(str(i) for i in ids) + ('\n' if ids else ''))
openw('ids_att_to_ner.txt', att_ids('ris_att.csv'))   # guards skip present ones
openw('ids_att_to_ris.txt', att_ids('ner_att.csv'))
openw('ids_to_ner.txt', [x['ID'] for x in m_ris2ner])
openw('ids_to_ris.txt', [x['ID'] for x in m_ner2ris])
print(f"content: ris->nerezi {len(m_ris2ner)} | nerezi->ris {len(m_ner2ris)}")
print(f"attachments: ris {len(att_ids('ris_att.csv'))} nerezi {len(att_ids('ner_att.csv'))}")
PY

# ---------- 3. uploads file sync (plain pipes; ris.mk bytes win on conflict) ----------
if [[ $SKIP_FILES -eq 0 ]]; then
  echo "-- uploads: nerezi -> ris.mk (additive, existing kept)"
  $SSH_A asusP5B 'sudo tar -cf - -C /home/jovan/dockerapp/wordpress/wordpress/wp-content uploads' 2>/dev/null \
    | $SSH_A ris.mk "ssh -T -o BatchMode=yes jovan@192.168.122.240 'sudo tar -xf - --skip-old-files --numeric-owner --owner=33 --group=33 -C /var/www/html/wordpress/wp-content/'" && echo ok || echo "WARN nerezi->ris files"
  echo "-- uploads: ris.mk -> nerezi (overwrite mode: canonical bytes)"
  $SSH_A ris.mk "ssh -T -o BatchMode=yes jovan@192.168.122.240 'sudo tar -cf - -C /var/www/html/wordpress/wp-content uploads'" 2>/dev/null \
    | $SSH_A asusP5B 'sudo tar -xf - --numeric-owner --owner=33 --group=33 -C /home/jovan/dockerapp/wordpress/wordpress/wp-content/' && echo ok || echo "WARN ris->nerezi files"
fi

# ---------- 4. export-chunk + insert on target ----------
run_dir() { # ris2ner | ner2ris
  local dir=$1 idsfile SRC_HOST DST_HOST_NAME
  if [[ $dir == ris2ner ]]; then idsfile="$RUN/ids_to_ner.txt"; SRC_HOST=ris.mk; DST_HOST_NAME=nerezi.ris.mk
  else idsfile="$RUN/ids_to_ris.txt"; SRC_HOST=nerezi.ris.mk; DST_HOST_NAME=ris.mk; fi
  local splitdir="$RUN/split-$dir"; mkdir -p "$splitdir"
  split -l 700 "$idsfile" "$splitdir/part-" 2>/dev/null || return 0
  local n=0
  for part in "$splitdir"/part-*; do
    [[ -s $part ]] || continue
    n=$((n+1))
    echo "[$dir] chunk $n ($(wc -l < "$part") ids) $(date -TIs 2>/dev/null || date -Is)"
    # export on source -> local
    if [[ $dir == ris2ner ]]; then
      scp -q -o BatchMode=yes "$part" ris.mk:/tmp/syncwp/ids.txt 2>/dev/null
      $SSH_A ris.mk "rm -f /tmp/syncwp/bundle.json && scp -o BatchMode=yes -q /tmp/syncwp/ids.txt jovan@192.168.122.240:/tmp/ids.txt &&
        ssh -o BatchMode=yes -o ServerAliveInterval=10 -o ServerAliveCountMax=6 -o ConnectTimeout=15 jovan@192.168.122.240 'sudo rm -f /tmp/bundle.json && $RIS_WP eval-file /tmp/syncwp/export-side.php /tmp/ids.txt /tmp/bundle.json && test -s /tmp/bundle.json' &&
        scp -o BatchMode=yes -q jovan@192.168.122.240:/tmp/bundle.json /tmp/syncwp/bundle.json" \
        || echo "[$dir] chunk $n EXPORT FAILED"
      scp -q -o BatchMode=yes ris.mk:/tmp/syncwp/bundle.json "$RUN/bundle-$dir-$n.json" 2>/dev/null
    else
      scp -q -o BatchMode=yes "$part" asusP5B:/tmp/syncwp/ids.txt 2>/dev/null
      $SSH_A asusP5B "rm -f /tmp/syncwp/bundle.json && docker cp /tmp/syncwp/ids.txt wordpress_web-server_1:/tmp/ids.txt >/dev/null &&
        docker exec wordpress_web-server_1 rm -f /tmp/bundle.json &&
        docker exec -u www-data wordpress_web-server_1 php /var/tmp/wp-cli.phar --allow-root --skip-plugins --skip-themes --path=/var/www/html eval-file /tmp/export-side.php /tmp/ids.txt /tmp/bundle.json &&
        docker cp wordpress_web-server_1:/tmp/bundle.json /tmp/syncwp/bundle.json"
      scp -q -o BatchMode=yes asusP5B:/tmp/syncwp/bundle.json "$RUN/bundle-$dir-$n.json" 2>/dev/null
    fi
    [[ -s "$RUN/bundle-$dir-$n.json" ]] || { echo "[$dir] chunk $n EXPORT MISSING"; continue; }
    # insert on target
    if [[ $dir == ris2ner ]]; then
      scp -q -o BatchMode=yes "$RUN/bundle-$dir-$n.json" asusP5B:/tmp/syncwp/bundle.json 2>/dev/null
      $SSH_A asusP5B "docker cp /tmp/syncwp/bundle.json wordpress_web-server_1:/tmp/bundle.json >/dev/null &&
        docker exec -u www-data wordpress_web-server_1 php /var/tmp/wp-cli.phar --allow-root --skip-plugins --skip-themes --path=/var/www/html eval-file /tmp/insert-side.php /tmp/bundle.json $SRC_HOST $DST_HOST_NAME content" \
        | tee -a "$RUN/insert-$dir.log" | grep -c '^OK ' | sed 's/^/  inserted: /'
    else
      scp -q -o BatchMode=yes "$RUN/bundle-$dir-$n.json" ris.mk:/tmp/syncwp/bundle.json 2>/dev/null
      $SSH_A ris.mk "scp -o BatchMode=yes -q /tmp/syncwp/bundle.json jovan@192.168.122.240:/tmp/bundle.json &&
        ssh -o BatchMode=yes -o ServerAliveInterval=10 -o ServerAliveCountMax=6 -o ConnectTimeout=15 jovan@192.168.122.240 '$RIS_WP eval-file /tmp/syncwp/insert-side.php /tmp/bundle.json $SRC_HOST $DST_HOST_NAME content'" \
        | tee -a "$RUN/insert-$dir.log" | grep -c '^OK ' | sed 's/^/  inserted: /'
    fi
    rm -f "$RUN/bundle-$dir-$n.json"
  done
}
echo "-- insertion passes (content; attachments come along via ids in bundle only if listed)"
# NOTE: attachment posts travel inside the SAME content bundles? No — they need
# their own pass AFTER files are in place, BEFORE thumbnails matter:
att_pass() { # ris2ner|ner2ris — attachments (files already synced in step 3)
  local dir=$1 ids SRC_HOST DST_HOST_NAME
  if [[ $dir == ris2ner ]]; then ids="$RUN/ids_att_to_ner.txt"; SRC_HOST=ris.mk; DST_HOST_NAME=nerezi.ris.mk
  else ids="$RUN/ids_att_to_ris.txt"; SRC_HOST=nerezi.ris.mk; DST_HOST_NAME=ris.mk; fi
  [[ -s $ids ]] || return 0
  echo "-- attachment pass $dir: $(wc -l < "$ids") ids"
  if [[ $dir == ris2ner ]]; then
    scp -q -o BatchMode=yes "$ids" ris.mk:/tmp/syncwp/ids.txt 2>/dev/null
    $SSH_A ris.mk "rm -f /tmp/syncwp/bundle.json && scp -o BatchMode=yes -q /tmp/syncwp/ids.txt jovan@192.168.122.240:/tmp/ids.txt &&
      ssh -o BatchMode=yes -o ServerAliveInterval=10 -o ServerAliveCountMax=6 -o ConnectTimeout=15 jovan@192.168.122.240 'sudo rm -f /tmp/bundle.json && $RIS_WP eval-file /tmp/syncwp/export-side.php /tmp/ids.txt /tmp/bundle.json && test -s /tmp/bundle.json' &&
      scp -o BatchMode=yes -q jovan@192.168.122.240:/tmp/bundle.json /tmp/syncwp/bundle.json" || echo "[att $dir] EXPORT FAILED"
    scp -q -o BatchMode=yes ris.mk:/tmp/syncwp/bundle.json "$RUN/bundle-att-$dir.json" 2>/dev/null
    [[ -s "$RUN/bundle-att-$dir.json" ]] || { echo "[att $dir] bundle missing/empty — skip"; return 0; }
    scp -q -o BatchMode=yes "$RUN/bundle-att-$dir.json" asusP5B:/tmp/syncwp/bundle.json 2>/dev/null
    $SSH_A asusP5B "docker cp /tmp/syncwp/bundle.json wordpress_web-server_1:/tmp/bundle.json >/dev/null &&
      docker exec -u www-data wordpress_web-server_1 php /var/tmp/wp-cli.phar --allow-root --skip-plugins --skip-themes --path=/var/www/html eval-file /tmp/insert-side.php /tmp/bundle.json $SRC_HOST $DST_HOST_NAME attachment" \
      | tee -a "$RUN/insert-$dir-att.log" | grep -cE '^OK ' | sed 's/^/  att-inserted(ner): /'
  else
    scp -q -o BatchMode=yes "$ids" asusP5B:/tmp/syncwp/ids.txt 2>/dev/null
    $SSH_A asusP5B "rm -f /tmp/syncwp/bundle.json && docker cp /tmp/syncwp/ids.txt wordpress_web-server_1:/tmp/ids.txt >/dev/null &&
      docker exec wordpress_web-server_1 rm -f /tmp/bundle.json &&
      docker exec -u www-data wordpress_web-server_1 php /var/tmp/wp-cli.phar --allow-root --skip-plugins --skip-themes --path=/var/www/html eval-file /tmp/export-side.php /tmp/ids.txt /tmp/bundle.json &&
      docker cp wordpress_web-server_1:/tmp/bundle.json /tmp/syncwp/bundle.json" || echo "[att $dir] EXPORT FAILED (ner)"
    scp -q -o BatchMode=yes asusP5B:/tmp/syncwp/bundle.json "$RUN/bundle-att-$dir.json" 2>/dev/null
    [[ -s "$RUN/bundle-att-$dir.json" ]] || { echo "[att $dir] bundle missing/empty — skip"; return 0; }
    scp -q -o BatchMode=yes "$RUN/bundle-att-$dir.json" ris.mk:/tmp/syncwp/bundle.json 2>/dev/null
    $SSH_A ris.mk "scp -o BatchMode=yes -q /tmp/syncwp/bundle.json jovan@192.168.122.240:/tmp/bundle-in.json &&
      ssh -o BatchMode=yes -o ServerAliveInterval=10 -o ServerAliveCountMax=6 -o ConnectTimeout=15 jovan@192.168.122.240 '$RIS_WP eval-file /tmp/syncwp/insert-side.php /tmp/bundle-in.json $SRC_HOST $DST_HOST_NAME attachment'" \
      | tee -a "$RUN/insert-$dir-att.log" | grep -cE '^OK ' | sed 's/^/  att-inserted(ris): /'
  fi
  rm -f "$RUN"/bundle-att-*.json
}
att_pass ris2ner
att_pass ner2ris
[[ -s "$RUN/ids_to_ner.txt" ]] && run_dir ris2ner
[[ -s "$RUN/ids_to_ris.txt" ]] && run_dir ner2ris

# ---------- 5. look sync (ris.mk -> nerezi only) ----------
if [[ $SKIP_LOOK -eq 0 ]]; then
  echo "-- look sync ris.mk -> nerezi"
  $SSH_A ris.mk "ssh -o BatchMode=yes -o ServerAliveInterval=10 -o ServerAliveCountMax=6 -o ConnectTimeout=15 jovan@192.168.122.240 '$RIS_WP eval-file /tmp/syncwp/look-export.php /tmp/look.json' &&
    scp -o BatchMode=yes -q jovan@192.168.122.240:/tmp/look.json /tmp/syncwp/look.json"
  scp -q -o BatchMode=yes ris.mk:/tmp/syncwp/look.json "$RUN/look.json" 2>/dev/null
  echo "-- theme files ris.mk -> nerezi (overwrite)"
  $SSH_A ris.mk "ssh -T -o BatchMode=yes jovan@192.168.122.240 'sudo tar -cf - -C /var/www/html/wordpress/wp-content/themes gridsby gridsby-child'" 2>/dev/null \
    | $SSH_A asusP5B 'sudo tar -xf - --numeric-owner --owner=33 --group=33 -C /home/jovan/dockerapp/wordpress/wordpress/wp-content/themes/' && echo themes-copied
  scp -q -o BatchMode=yes "$RUN/look.json" asusP5B:/tmp/syncwp/look.json 2>/dev/null
  $SSH_A asusP5B "docker cp /tmp/syncwp/look.json wordpress_web-server_1:/tmp/look.json >/dev/null &&
    docker exec -u www-data wordpress_web-server_1 php /var/tmp/wp-cli.phar --allow-root --skip-plugins --skip-themes --path=/var/www/html eval-file /tmp/look-import.php /tmp/look.json"
fi

# ---------- 6. flush + yoast + report ----------
echo "-- final flush + yoast"
$SSH_A asusP5B "$NER_WP rewrite flush" >/dev/null && echo ner-flushed
ris_vm "$RIS_WP rewrite flush" >/dev/null && echo ris-flushed
$SSH_A asusP5B "nohup bash -c 'docker exec -u www-data wordpress_web-server_1 php /var/tmp/wp-cli.phar --allow-root --path=/var/www/html yoast index --skip-confirmation > /tmp/yoast-sync.log 2>&1' >/dev/null 2>&1 & echo yoast-ner-started"
$SSH_A ris.mk "ssh -o BatchMode=yes -o ServerAliveInterval=10 -o ServerAliveCountMax=6 -o ConnectTimeout=15 jovan@192.168.122.240 'nohup bash -c \"$RIS_WP yoast index --skip-confirmation > /tmp/yoast-sync.log 2>&1\" >/dev/null 2>&1 & echo yoast-ris-started'"
echo "-- counts after:"
printf "nerezi posts: %s  pages: %s  atts: %s\n" \
  "$($SSH_A asusP5B "$NER_WP post list --post_type=post --post_status=publish --format=count" 2>/dev/null)" \
  "$($SSH_A asusP5B "$NER_WP post list --post_type=page --post_status=publish --format=count" 2>/dev/null)" \
  "$($SSH_A asusP5B "$NER_WP post list --post_type=attachment --post_status=inherit --format=count" 2>/dev/null)"
printf "ris.mk  posts: %s  pages: %s  atts: %s\n" \
  "$(ris_vm "$RIS_WP post list --post_type=post --post_status=publish --format=count" 2>/dev/null)" \
  "$(ris_vm "$RIS_WP post list --post_type=page --post_status=publish --format=count" 2>/dev/null)" \
  "$(ris_vm "$RIS_WP post list --post_type=attachment --post_status=inherit --format=count" 2>/dev/null)"
grep -h '^FAIL' "$RUN"/insert-*.log 2>/dev/null | head -20 | sed 's/^/FAIL: /'
echo "== syncwp done (log: $LOG) =="

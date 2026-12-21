# AGENTS.md — wp_kc_nerezi runbook

Stateful log + operational playbook. Future agent sessions: read this fully before
touching anything. Convention: secrets are **never** committed here or in git.

## 0. Environment facts (verified 2026-12-18)

### asusP5B (host of the nerezi WordPress)
- `ssh asusP5B` (= 10.10.0.1, user jovan, key auth). Ubuntu 22.04.
- WP stack: docker compose at **`~/dockerapp/wordpress`**
  - `wordpress_web-server_1` — custom image built from `php.Dockerfile`, serves `:8085` → container :80,
    web root `/var/www/html` = host `~/dockerapp/wordpress/wordpress/`, WP install at web root.
  - `wordpress_mysql-server_1` — DB `wordpress`, user `jovan_word`, host via static IP 192.168.1.14
    (network `hauser_vpcbr`, web = 192.168.1.13).
- wp-cli (installed this session): `/var/tmp/wp-cli.phar`, run as:
  `docker exec -u www-data wordpress_web-server_1 php /var/tmp/wp-cli.phar <cmd> --allow-root --path=/var/www/html`
  (**`docker cp` the phar into the container after every rebuild**.)
- Post-Phase-2 stack: WP 7.2 / PHP 8.3 / MySQL **8.0** (volume `wordpress_mysql-data-8`; old 5.7 volume kept).
  Passwords: `~/dockerapp/wordpress/.env` (root) and `dbuser.pass` (app user) — both 0600, never in git.
- Apache vhosts (host): `nerezi.duckdns.org*` and `nerezi.ris.mk*` (both `-le-ssl` pairs in
  `/etc/apache2/sites-available`, symlinked from sites-enabled). Both proxy catch-all → `:8085`,
  plus `/owncloud/` (8086) and `/transmission/` (9091) on the ris.mk twin; `<Location /> Require ip
  192.168.100.0/24 192.168.1.0/24 10.9.0.0/24 10.10.0.0/24` fence.
- DNS for `nerezi.ris.mk`: public + WG (kozle `10.9.0.1` **and** asusP5B `10.10.0.1` dnsmasq-wireguard
  both → 192.168.1.40); laptop `/etc/hosts` entry. Fence ⇒ 403 from public internet (by design).
- GitHub: `ssh -T git@github.com` works as **jstosic**; repo `jstosic/wp_kc_nerezi` (this repo).

### ris.mk WordPress (migration target, for Phase 4 only)
- Chain: `ssh ris.mk` (kozle, 10.9.0.1) → `ssh jovan@192.168.122.240` (new_word VM).
- new_word: Ubuntu 24.04, WP **7.2**, PHP 8.3.6, MySQL 8.0, files `/var/www/html/wordpress`,
  wp-cli `/var/tmp/wp-cli.phar` (`sudo -u www-data php8.3 /var/tmp/wp-cli.phar ... --path=/var/www/html/wordpress`).
- Keycloak SSO already live there (client `wordpress`); realm `ris`, issuer `https://sso.ris.mk/realms/ris`.

### Keycloak (kozle)
- `~/dockerapp/keycloak` (repo, GitHub docs), containers `keycloak` + `keycloak-postgres`,
  LAN `http://10.9.0.1:8180` / public `https://sso.ris.mk` (Apache proxy, admin console blocked).
- Realm `ris` clients: hauser-prod, hauser-test, musicstream, wordpress, (+ new: wordpress-nerezi).
- Registration/admin tooling: `~/dockerapp/keycloak/scripts/` (register-app-client.sh etc.).

## 1. Agreed scope (owner decisions 2026-12-18)
- Full modernization: latest WP + PHP 8.3 + MySQL 8.0 (no EOL left behind).
- Prune dead/dangerous plugins (list in Phase 2 log).
- SSO exactly like ris.mk blog: WP admin renamed `jovan` ↔ realm user `jovan` (email-linked),
  random local fallback password, `?jovanlocal` break-glass, no auto-provisioning.
  Separate Keycloak client `wordpress-nerezi` (independent secret).
- Content merge: insert the **20** posts unique to nerezi into ris.mk, **preserving post_date**
  (2 same-title-later-repost posts skipped by owner decision).

## 2. Phase log

### Phase 0 — backup & tooling — DONE 2026-12-18
- `scripts/backup-wordpress.sh` on asusP5B; run tag **`20261218-pre`** → `~/dockerapp/wordpress/Backup/20261218-pre/`:
  - `db.sql.gz` (mysqldump `--single-transaction`, "Dump completed" verified, 24 tables)
  - `webroot.tar.gz` (1.8 GB, 14145 entries, gzip -t OK)
  - `mysql-volume.tar.gz` (crash-consistent volume copy, gzip -t OK) + `SHA256SUMS`
- wp-cli: `/var/tmp/wp-cli.phar` (host) + `docker cp`'d to `wordpress_web-server_1:/var/tmp/wp-cli.phar`.
  **Re-copy after every container rebuild.** Helper alias used everywhere below:
  `WP="docker exec -u www-data wordpress_web-server_1 php /var/tmp/wp-cli.phar --allow-root --path=/var/www/html"`

### Phase 1 — domain switch → nerezi.ris.mk — DONE 2026-12-18
- `$WP search-replace "nerezi.duckdns.org" "nerezi.ris.mk"` → **3229 replacements** (dry-run matched).
  home/siteurl now `https://nerezi.ris.mk`; `rewrite flush --hard`.
- Deleted plugin **really-simple-ssl** here (was scheduled for Phase 2 anyway): with TLS terminated by the
  host Apache it can only cause redirect loops (it 301'd http→https on every proxied request).
- Verified from LAN (in fence): `https://nerezi.ris.mk/` → **200, 0 redirects**, all internal links on the new
  domain, zero duckdns refs; legacy upload URLs `/wordpress/wp-content/uploads/...` still resolve 200 (via .htaccess).
- Legacy `https://nerezi.duckdns.org/` still serves the same site (200) — untouched, canonical now points to ris.mk.
- Known cosmetic leftovers: `sm_status` option (Smush cache) mentions old domain, regenerates; canonical on the
  duckdns name shows http (vhost sends no X-Forwarded-Proto; duckdns vhost intentionally left untouched).

### Phase 2 — modernization — DONE 2026-12-18
- **Core 5.7.22 → 7.2** + **PHP 7.2.34 → 8.3.38** + **MySQL 5.7.41 → 8.0.32**, all on the same day.
- PHP: `php.Dockerfile` rewritten (`FROM php:8.3-apache`, exts: mysqli pdo_mysql calendar exif gettext pcntl
  shmop sockets sysv* mbstring gd zip intl; old kept as `php.Dockerfile.bak-72-20261218`). `docker-compose.yaml`:
  `container_name:` pins added (compose v1 broke on `up`; use `docker compose` v2 from now on),
  `image: mysql:8.0`, root pw now `${MYSQL_ROOT_PASSWORD}` from `.env` (0600; also `dbuser.pass` = app user pw).
- **Core-update lesson (cost hours):** `wp core update` can't run on PHP 7.2 (WP 7.2 needs ≥7.4) and
  wp-cli bootstrap dies on 5.7-under-8.3 deprecations → did **filesystem package replacement** from
  `/tmp/wplast/wordpress`. Critical: replace **top-level *.php too** — old 5.7 `wp-settings.php` survived the
  first rsync and pulled deleted 5.7 files (duplicate-class fatal `WP_Metadata_Lazyloader`). Verified with
  `cmp` per file. Old dirs kept in `~/dockerapp/wordpress/quarantine-20261218/` + `wp-*.old-5722`.
- **Sandbox pattern (recommended):** clone DB → `wordpress_test` + stage whole site at
  `/var/tmp/wp72` inside the container; iterate there, apply the proven steps live. (Remember: app DB user
  needs grants on the clone DB too.) `wordpress_test` dropped after use.
- MySQL 8.0: fresh volume **`wordpress_mysql-data-8`** (old `wordpress_mysql-data` untouched = rollback),
  dump imported, `jovan_word@192.168.1.13` recreated with **rotated password** (old exposed `Coshy…` gone;
  stale `@192.168.1.210` user dropped). wp-config.php → owner www-data **0600**, DB_PASSWORD rotated.
- Plugins: deleted the 9 prune-list + updated 15/15 (Yoast 16.4→29.1, CF7 5.4→6.2.6, ACF 5.9→6.8, NGG 3.11→4.8
  …). **gridsby theme patched:** PHP4-style widget constructors renamed to `__construct()` in
  `widgets/video-widget.php` + `widgets/contact-info.php` (required for PHP 8; works on old WP too).
- **HTTPS finalization:** host `nerezi.ris.mk-le-ssl.conf` now sends `X-Forwarded-Proto/Port` (mod_headers) →
  `is_ssl()` true in container → `site_url()` emits https (was silently http → mixed content; root cause was
  core `set_url_scheme()` deriving scheme from `is_ssl()`). Also `search-replace http://nerezi.ris.mk →
  https://…` (4 hits) + one `home/siteurl` fix-back. Legacy duckdns vhost left untouched.
- Extra dumps: `Backup/20261218-pre-coreupdate/db.sql.gz`, `Backup/20261218-pre-mysql8/db.sql.gz`.
- Health after: front 200 / 0 redirects / ~123 https links / 0 mixed-content, login 200, posts intact,
  cron events listed. `phpinfo.php`, `test.html`, `wp-settings.php.save` deleted.

### Phase 3 — Keycloak SSO (wordpress-nerezi) — DONE 2026-12-18
- Keycloak client **`wordpress-nerezi`** in realm `ris` (id `ec9ba20c-1aa4-4a64-9ca7-b0e25e13cf32`),
  confidential, standard flow; redirectUris `https://nerezi.ris.mk/wp-login.php` +
  `https://nerezi.ris.mk/wp-admin/admin-ajax.php*`; `post.logout.redirect.uris=https://nerezi.ris.mk`.
  Secret = hex(32B) via `secrets.token_hex`, only in the site wp-config.
- WP user 1 renamed `jovan_word` → **`jovan`**, email `jovan@ris.mk` (authorship by ID untouched);
  random fallback password → **`~/wp-local-fallback-jovan-nerezi.txt`** (0600, asusP5B home — no git).
- Plugin `daggerhart-openid-connect-generic` **3.12.0** (same as ris.mk). wp-config `OIDC_*` constants
  (issuer `https://sso.ris.mk/realms/ris` + 5 endpoints, client `wordpress-nerezi`); option
  `openid_connect_generic_settings` copied from new_word (login_type=auto, create=0, link by username/email,
  PKCE) with `redirect_uri=https://nerezi.ris.mk/wp-login.php`.
- mu-plugin `oidc-local-backdoor.php` twin (`?jovanlocal` renders local form; LAN allowlist filters
  dropped — container reaches sso.ris.mk publicly, cert verifies fine).
- **E2E verified via Playwright** (throwaway realm user `e2etmp` + WP subscriber, deleted after):
  login → KC sign-in → code flow → wp-admin dashboard ✓; logout → KC logout → returns to pinned
  `https://nerezi.ris.mk` ✓; session teardown (fresh creds asked again) ✓.
- Two gotchas solved: (1) KC auto-generated secret had special chars → naive wp-config rewrite silently
  truncated (`unauthorized_client` at token exchange); fixed by hex-secret + Python line rewrite
  (`const_len=64` verified). (2) DB was stuck at db_version **49752** (intermediate-era `update-db`) while
  files need **64486** → every admin page forced "Database Update Required"; `wp core update-db` applied
  the whole 6.x→7.2 schema for real. Admin pages now clean.
- Docs: wp_keycloak repo (kozle) documents the twin client — commit `b88c1b6`.
- KC admin API note: secret PUT path `/client-secret` is 404 on KC26 here — rotate via full client-rep
  PUT with `secret` field. Bash gotcha: `UID` is readonly (use `USERID`).

### Phase 4 — migrate 20 posts → ris.mk (dates preserved) — DONE 2026-12-18
- Pre-merge backup of the **ris.mk** DB: `new_word:~/backups-pre-merge/ris-pre-merge.sql` (209 MB).
- Bundle: `export-posts.php` (wp eval-file) on asusP5B → 20 posts + meta (skips: `_edit_lock`,
  `_edit_last`, `_yoast_wpseo_primary_category`, `ctx_ps_security`, `_bsf_post_type`, `_wp_old_slug`)
  + category/tag by name → `posts20.json` (all `post`, `publish`, **zero attachments/uploads/imgs in any
  of the 20** — no file transfer needed). Scripts archived in `scripts/`.
- Insert: `insert-posts.php` on new_word — guards skip slug- or exact-date collisions; author → 1
  (`jovan`); dates/slug/status preserved (`import`+`edit_date`); links `nerezi.ris.mk → https://ris.mk`;
  terms by name (none needed creating — "Information" was not actually used by these 20).
  **Result: 18 inserted (ids 402622–402639), dates verified 18/18 exact; `wp rewrite flush` done;
  Yoast backfill via `wp yoast index --skip-confirmation` (only 15 indexables were missing).**
- **Guards caught 2 more re-posts** (same slug already on ris.mk, dates differ — same class as the
  owner-excluded 3659/3834): `3862 predictable-network-interface-names` (ris.mk 2019-01-18, 4d later) and
  `3868 steps-and-skips` (ris.mk 2019-04-17 08:28:44, ~4min later) → left skipped, 18 of 20 moved.
  **Owner confirmed (2026-12-18): leave skipped.**
- Spot checks 200: `/helpipa-standard-german-wikipedia/`, `/virtualbox-…-stack-overflow-2/`,
  `/piezoelectric-energy-harvesting/`.
- Post-merge verify dump kept: `new_word:/tmp/ris-pre-merge.sql` also serves as the rollback anchor;
  inserted posts deletable by id range if ever needed.

## 2b. Phase 5 — full content sync + `syncwp` command — DONE 2026-12-18
Goal (owner): both sites host identical content; either can serve during an outage of the other;
post on whichever is up, then run `syncwp` to reconcile. Look of nerezi.ris.mk = look of ris.mk.

### The command
- `syncwp` (no args), installed on **this workstation**: entry `~/.local/bin/syncwp` → engine
  `~/.local/share/syncwp/syncwp.sh` + `export-side.php` `insert-side.php` `look-export.php`
  `look-import.php` (also archived in this repo `scripts/`). Must run where ssh keys to asusP5B
  AND ris.mk→new_word exist (this laptop); each run logs to `/tmp/opencode/tempfiles/syncwp.XXXX/run.log`.
- Flags: `--skip-files` (no uploads/theme transfer), `--skip-look` (no theme/menu/widget sync).

### What it does (idempotent, additive — NEVER deletes or edits existing posts)
1. Deploys its 4 PHP scripts to both sites (containers: `/tmp/` in web container; VM: `/tmp/syncwp/`).
2. Inventories posts/pages (date+slug) and attachments (guid) on both sides; diffs by exact
   `post_date` OR slug.
3. Uploads files both ways: nerezi→ris `--skip-old-files` (additive, ris.mk wins), ris→nerezi
   overwrite (ris.mk bytes canonical). `sudo tar --numeric-owner --owner=33 --group=33` on both
   ends (uploads dirs are www-data-owned 775).
4. Attachment posts inserted first (guard: `_wp_attached_file` exists as post AND file on disk),
   then content posts (guard: exact post_date or slug). Authors by user_login, terms by name
   (auto-created), dates/slug/status verbatim (`import`+`edit_date`), uploads URLs rewritten to
   target host (+/wordpress path), guid rebuilt from target baseurl, `_thumbnail_id`/`post_parent`
   remapped via persistent `/tmp/syncwp-idmap.json` on each target.
5. Look sync (ris.mk → nerezi ONLY): gridsby + gridsby-child files copied (overwrites the Phase 2
   PHP4-constructor patch — VM version already PHP 8.3-safe), then `look-import.php`: rebuilds nav
   menus by name (items deleted/re-added, parents+order restored), applies theme_mods/widgets/
   sidebars with menu term-id remapping, activates same theme. SSO/user/plugin options untouched.
6. `wp rewrite flush` both ends + `wp yoast index` detached; final counts printed; FAIL lines shown.

### First-run results (full sync, 2026-12-18)
- Files: nerezi→ris.mk additive ok; ris.mk→nerezi 2.4 GB canonical copy ok.
- Attachments: **2,035** attachment posts inserted on nerezi (rest skipped = already present).
- Content: **6,710 of 6,762** inserted on nerezi (≈50 skipped as date/slug collisions = posts that
  existed on both sites with slightly different dates pre-fork — by design, never duplicated).
- Reverse: 2 posts + 17 attachments moved nerezi→ris.mk.
- Look: gridsby + gridsby-child copied, look-import applied (87 options, menus `ris menu`(11) +
  `NewMenu`(1) rebuilt, locations remapped, theme activated).
- Final: **nerezi 6781 posts / 8 pages / 2207 atts vs ris.mk 6831 / 8 / 2212** — identical content
  modulo the intended collision-skips. Spot checks 200: home (gridsby + menu), post, image file.

### Gotchas found & fixed during first run (all now handled in the engine)
- VM `/tmp/syncwp` arrived mode **764** (no +x) → www-data could not traverse it; every eval-file
  said "does not exist". Deploy step now chmods 755 and self-tests www-data readability.
- `/tmp/bundle.json` ownership collisions (jovan-rooted file blocks www-data writer and vice versa)
  → export hard-fails on write error now; import uploads use separate `/tmp/bundle-in.json`; every
  hop rm -f's the relay file first; local bundles checked non-empty before insert.
- `wp_get_nav_menu_items(…, ARRAY_A)` returns **objects** on current WP → look-export/import cast
  `(array)` explicitly.
- One unreadable root-owned file under VM uploads made `tar -cf` exit 2 → all tars run via sudo.
- The asusP5B↔kozle tunnel can silently wedge (ping fine, TCP stuck): ssh now uses
  `ServerAliveInterval=10 ServerAliveCountMax=6 ConnectTimeout=15` everywhere; a wedged run dies in
  ~60 s and the next `syncwp` resumes (everything idempotent).
- kozle/VM clocks run ~65 min behind the workstation — timestamps in their `ls`/logs are misleading.
- Never edit `syncwp.sh` while it runs (bash reads the file as it executes → corrupts later lines).

### Known limits / gotchas
- Attachment-less guard relies on `_wp_attached_file` uniqueness; re-uploaded identical filenames
  under a different path insert as a second attachment (correct behavior).
- If the same post is edited on BOTH sites between syncs, the FIRST inserted wins, edits after
  that are not propagated (additive only). Re-posted copies with different dates on both sides
  = both may appear (only exact date or slug collisions are skipped).
- `pkill -f syncwp` self-matches the calling shell — use pgrep+kill by PID.
- 2.4 GB uploads pipe through kozle; expect ~10–30 min first run, minutes afterwards (skip-existing).
- Yoast runs detached (`/tmp/yoast-sync.log` on both sites) — check later if counts matter.

## 3. Emergency / rollback
- SSO misbehaves: `docker exec -u www-data wordpress_web-server_1 php /var/tmp/wp-cli.phar plugin deactivate daggerhart-openid-connect-generic --allow-root --path=/var/www/html`
- Local login while plugin active: `https://nerezi.ris.mk/wp-login.php?jovanlocal`
- Keycloak client delete (5 s) via admin console on kozle; WP side unaffected (falls back to local).
- Full stack rollback = restore Phase 0 artifacts (see Phase 0 log for exact names + commands).

## 4. Passwords / secrets locations (values deliberately NOT here)
- WP DB creds: `~/dockerapp/wordpress/wordpress/wp-config.php` (0600, root-owned).
- WP admin local fallback (`jovan`): file on asusP5B `~/wp-local-fallback-jovan-nerezi.txt` — owner:
  copy into password manager, then `shred -u` it.
- Keycloak client secret (`wordpress-nerezi`): wp-config constant on asusP5B + 0600 backup file on kozle; never in DB dumps/git/chat.

## 2c. Phase 5b — sidebar buttons + landing-page parity — DONE 2026-12-18
- nerezi sidebar missing `Log in` + `Advanced search` = widgets from plugins NOT present there:
  **custom-meta-widget** + **category-wise-search** (widget placement had already been copied by
  look-sync; only the plugins were missing). Both now active on nerezi.
- **CRITICAL plugin gotcha:** stock `category-wise-search` uses `create_function()` (PHP <8) and
  fatals on PHP 8.3. The VM copy is PATCHED (create_function line → closure). nerezi runs the copy
  tarred from the VM. NEVER `wp plugin update` it on either side without re-applying the patch;
  keep copies in sync: `ssh ris.mk "ssh jovan@192.168.122.240 'sudo tar -cf - -C <wp>/wp-content/plugins category-wise-search'" | ssh asusP5B 'sudo tar -xf - --numeric-owner --owner=33 --group=33 -C <wp>/wp-content/plugins/'`
- Landing parity: `sticky_posts` (84 ids on ris.mk, includes some page ids — harmless) remapped to
  nerezi ids by SLUG via `scripts/sticky-export.php` (VM) + `scripts/sticky-apply.php` (nerezi);
  4 re-posted `-js` slugs mapped by exact post_date fallback (`scripts/sticky-fix4.php`) onto their
  `-wikipedia-the-free-encyclopedia` twins (pre-fork posts share numeric ids on both sites anyway).
- `blogname` deliberately never synced: ris.mk = "RIS …", nerezi = "NEREZI …" (orientation).
- Verified: first sticky titles identical on both front pages; sidebar has Log in/Advanced search/
  search; both sites 200. Note: `syncwp` does NOT sync plugins — the two widgets' plugins are now
  part of the "look" and must exist on both sites by hand.

## Phase 6 — 2026 trip galleries (NextGEN) — 2026-12-20
Goal: 16 gallery posts (2024 Maldives → 2026 Vietnam) from NAS photo folders named by camera gear,
20–30 people-free photos each, on **nerezi.ris.mk first**; mirror to ris.mk (VM) only after user review.

- **Pre-snapshot (mandatory before changes):** `~/dockerapp/wordpress/Backup/20261220-presnapshot/nerezi-db-20261220.sql.gz`
  (asusP5B) + `/home/jovan/wp-snapshots-20261220/ris-mk-db-20261220.sql.gz` (VM). Dump via mysql container
  (`-uroot -p"$MYSQL_ROOT_PASSWORD"`), gzip-tested, complete marker present.
- **Selection pipeline** (scratch dirs under `/tmp/opencode/tempfiles/sheets-ws.*` + `pics2026.*` on asusP5B):
  `sheets.py` samples ≤80 candidates/gallery → contact sheets → assistant visually picks →
  `selections.tsv` (key, tile-idx) joined to `manifest.tsv` (full NAS path). 426 picks / 16 galleries.
- **Processing:** `prepare_galleries.py` — long-edge 2560px LANCZOS, JPEG q85 progressive, EXIF/GPS stripped,
  `exif_transpose` applied, clean names `<slug>-NNN.jpg`. NAS is mounted at `/disk5` on asusP5B (no SFTP).
- **Gallery ID alignment (CRITICAL for sync):** new galleries got **gid 100–115 on nerezi** (100=maldives … 115=vietnam-s22u),
  created via `wp ngg gallery create <slug> --author=jovan` then re-keyed to the fixed gid with SQL
  (`update wp_ngg_gallery set gid=…` + matching `wp_ngg_pictures.galleryid`). When mirroring to the VM,
  create in the SAME order/slugs and re-key to the SAME gids — `[ngg src="galleries" ids="<gid>" …]`
  in post content only works if gids match on both sites. (Legacy: nerezi 1–27, VM ≤43 — 100+ is collision-free forever.)
- **Deploy:** `deploy_galleries.sh <staging>` — copies slug dirs into `wp-content/gallery/` (owner 33:33, dirs 755 files 644),
  creates+rekeys gallery, imports images (`wp ngg image import --filename=… --gallery=…`), publishes post
  `[ngg src="galleries" ids="<gid>" display="basic_thumbnail" thumbnail_crop="0" images_per_page="40"]`
  in category **Travel (term 75)**. Idempotent: re-run skips existing galleries/images/posts.
  `wp ngg gallery create` REQUIRES `--author`; its stdout doesn't print the new gid reliably → look it up
  via `select max(gid) … where name='<slug>'`.
- **Result on nerezi:** 16 galleries gids 100–115 (426 images, thumbnails generated), posts
  12701…13129 published, titles `YYYY - Destination with GEAR`, pages 200, no fatals. `vietnam-a5pro` has
  only 12 images (folder was that small).
- **Post-adjustment (user request 2026-12-20):** all 16 posts moved from Travel(75) to **Photos (term 4, child of Photography 56)** via `wp post update <id> --post_category=4`, and added to the `sticky_posts` option (now 100 ids = old 84 + these 16). Gotcha: piping JSON into `wp option update` needs `docker exec -i` (stdin!).
: display fixed to site-standard 2x3 matrix — shortcode args now `images_per_page="6" number_of_columns="3"` (was 40 flat); pagination verified via `<post>/nggallery/page/N/` (NGG legacy rewrite).
- **Pending:** user review of nerezi → on approval mirror files+galleries (same slugs/gids/order) to VM;
  posts ride along via `syncwp --skip-files`… note syncwp does NOT sync `wp_ngg_*` tables or gallery files —
  galleries are manual on both sides by design.

### Phase 6b — legacy galleries 28-45 migrated VM→nerezi (2026-12-20)
User reported 3 old posts (Велосипетска тура 9825, Галичица-Гога 9826, Подгоричко/Лабуништа 9923) missing images
on nerezi: their `[ngg_images]/[ngg src]` shortcodes referenced gids 28-45 which existed only on the VM
(nerezi DB had just legacy 1-27). Fixed via `migrate_ngg.py` scratch tool:
- Copied `wp_ngg_gallery` + `wp_ngg_pictures` rows for gids 28-45 (18 galleries, 394 pictures) VM→nerezi
  (SQL over `wp db query`, strings as CONVERT(UNHEX(...)) — quote-proof pattern).
- **pid collision:** the new trip galleries had taken pids 1257-1682 on nerezi, colliding with legacy pids.
  Imported VM pictures with **pid +50000** and rewrote `sortorder="…"` pid lists in nerezi post content
  (posts 9825, 9826, 9823, 9813 fixed; old-style `[ngg src=…]` posts needed no rewrite).
  `wp_ngg_pictures` AUTO_INCREMENT bumped past 65k; `wp_ngg_gallery` past 45.
- Files tar-piped: `ssh ris.mk "ssh VM 'sudo tar -cf - -C <wp>/wp-content/gallery <dirs>'" | ssh asusP5B 'sudo tar -xf - --numeric-owner --owner=33 --group=33 -C <wp>/wp-content/gallery/'`
- **Post IDs are NOT equal across the two sites for 2018-era posts** (VM 9825 = a revision row!) — always
  match old posts by title/slug, never by ID.
- gids 44 (amanita-muscaria) & 45 (gulabka) migrated too, so the VM's 2019 mushroom posts will render
  correctly whenever syncwp carries them over.
- Verified: all 11 previously-broken posts now render thumbnails on nerezi.

### Phase 6c — trip galleries + posts mirrored nerezi→VM/ris.mk (2026-12-20, user-approved)
Final content per gallery: 15×50 photos, Platanidia 70D=45 (folder total), Vietnam A5PRO=12 (all remaining
folder frames are people shots). 762 images total. Selection: `selections.tsv` (round 1) + `selections2.tsv`
(round 2, 331 adds) + manifests under the sheets scratch dirs (ephemeral /tmp).
- Files: tar-piped `asusP5B:<wp>/wp-content/gallery/<16 slugs>` (incl. thumbs/) via workstation → VM tar -x
  with `--numeric-owner --owner=33 --group=33` (2.7G tree).
- DB (`mirror_vm.py`): wp_ngg_gallery rows 100-115 copied verbatim; wp_ngg_pictures copied with **pid +50000**
  (VM legacy uses ~6..1655; nerezi trip pics live at ~1583+). VM AUTO_INCREMENT bumped past max pid, gallery AI=116.
  Post shortcodes only reference gid → no content rewrite needed (gid parity = the whole point of the 100+ scheme).
- 16 posts inserted on VM via direct SQL INSERT wp_posts (UNHEX CONVERT pattern) → new ids 402660-402675,
  term_relationships to VM Photos term_taxonomy_id=4, guid rewritten to https://ris.mk/<slug>/, dates preserved
  (Vietnam e-m5 mk3 stays latest → first on both front pages, verified).
- **STICKY GOTCHA (self-inflicted, fixed):** initial sticky update mis-parsed the PHP serialized array
  (regex caught array KEYS as post ids → 183-entry garbage list). Repaired via `sticky_repair.py`: rebuilt the
  correct 100-id list by mapping nerezi's sticky ids → slugs → VM post ids (100/100 mapped).
  Remember: PHP serialized int arrays are i:key;i:value; PAIRS — parse pairs, not singles.
- Verified on ris.mk: per-gallery DB counts identical to nerezi, thumbnails 200, posts 200, front-page order
  matches (Vietnam e-m5 mk3 first).

### Phase 6d — front page = Photos only; /all-posts/ history page (2026-12-21, nerezi only)
User request: "Older posts" pagination must page through ONLY sticky/Photos posts; full history behind a
clickable "Recent Posts".
- `wp-content/mu-plugins/nerezi-archive.php` (NEW, survives theme updates):
  * `pre_get_posts` on main query `is_home()` → `cat=` Photos term (by slug, id 4 on nerezi). Older-posts pages
    therefore stay inside Photos.
  * `widget_title` filter wraps the Recent-Posts widget title in `<a href="/all-posts/">`.
- `themes/gridsby/page-allposts.php` (NEW, Template Name: All Posts): secondary WP_Query (all posts, 12/page,
  no stickies) swapped into `$GLOBALS['wp_query']` so the theme's `gridsby_the_posts_navigation()` paginates it;
  restored after. Page "All Posts" id 13480, slug `all-posts`, `_wp_page_template=page-allposts.php`.
- Pagination URL form for the page is `/all-posts/page/2/` (bare `/all-posts/2/` 301s there).
- Verified: home+/page/2/ contain only Photos posts; /all-posts/ + /all-posts/page/2/ show full history;
  sidebar title clickable; no fatals. NOT yet mirrored to the VM (mu-plugin + template + page) — mirror on request.

### Phase 6e — pagination behavior mirrored to kozle/ris.mk (2026-12-21)
Same mu-plugin + template + "All Posts" page (VM id 402676, slug all-posts, template page-allposts.php).
- VM got its own full-history list (ris.mk/all-posts/) and Photos-only home paging; verified 200s + continuity.
- FIX (VM-only bug, patched on BOTH sites): old WP on the VM calls widget_title with 1 arg -> closure must use
  default params `function ($title, $instance = array(), $id_base = '')` (ArgumentCountError 500'd /all-posts/).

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

### Phase 0 — backup & tooling
_(log appended as executed)_

### Phase 1 — domain switch → nerezi.ris.mk
_(log appended as executed)_

### Phase 2 — modernization (PHP 8.3 / latest WP / MySQL 8.0 / hardening)
_(log appended as executed)_

### Phase 3 — Keycloak SSO (wordpress-nerezi)
_(log appended as executed)_

### Phase 4 — migrate 20 posts → ris.mk (dates preserved)
_(log appended as executed)_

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

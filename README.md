# wp_kc_nerezi — nerezi.ris.mk WordPress: domain, security, SSO, content merge

Working repo for the 2026-12-18 modernization of the family-portal WordPress on
**asusP5B** (`nerezi.duckdns.org` → **`nerezi.ris.mk`**), in four phases:

1. **Domain switch** — site home/siteurl + all internal links → `https://nerezi.ris.mk`
2. **Security modernization** — WP 5.7.22/PHP 7.2/MySQL 5.7 → latest WP / **PHP 8.3** / **MySQL 8.0**, plugin updates + pruning of dead/dangerous plugins, config hardening
3. **Keycloak SSO** — admin login via realm `ris` (IdP `https://sso.ris.mk`), same recipe as the ris.mk blog (see `github.com/jstosic/wp_keycloak`)
4. **Content merge** — the 20 posts unique to this blog inserted into **ris.mk** (new_word VM) keeping original dates

Status, exact changes, rollback commands and the operational playbook: **AGENTS.md**.

## Cheat sheet (final state)

| What | Where |
|---|---|
| Blog (SSO login) | `https://nerezi.ris.mk/wp-login.php` → Keycloak at `sso.ris.mk` |
| Keycloak down? | `https://nerezi.ris.mk/wp-login.php?jovanlocal` → normal WP form |
| WP admin | user `jovan` / jovan@ris.mk (local fallback password: see AGENTS.md §Passwords) |
| SSO off-switch (SSH) | `docker exec -u www-data wordpress_web-server_1 php /var/tmp/wp-cli.phar plugin deactivate daggerhart-openid-connect-generic` |
| Stack | Docker compose in `~/dockerapp/wordpress` (web `:8085`, mysql `:3306` internal) |
| Backups (pre-change) | `~/dockerapp/wordpress/Backup/` — DB dump + site tarball + volume copy, dated `20261218-pre*` |

# wp_kc_nerezi — nerezi.ris.mk WordPress: domain, security, SSO, content merge

Working repo for the 2026-12-18 modernization of the family-portal WordPress on
**asusP5B** (`nerezi.duckdns.org` → **`nerezi.ris.mk`**), in five phases:

1. **Domain switch** — site home/siteurl + all internal links → `https://nerezi.ris.mk`
2. **Security modernization** — WP 5.7.22/PHP 7.2/MySQL 5.7 → latest WP / **PHP 8.3** / **MySQL 8.0**, plugin updates + pruning of dead/dangerous plugins, config hardening
3. **Keycloak SSO** — admin login via realm `ris` (IdP `https://sso.ris.mk`), same recipe as the ris.mk blog (see `github.com/jstosic/wp_keycloak`)
4. **Content merge** — the 20 posts unique to this blog inserted into **ris.mk** (new_word VM) keeping original dates
5. **Full sync + `syncwp`** — both sites now host identical content (posts, pages, media, look);
   the `syncwp` command reconciles them anytime (post on whichever site is up, sync later)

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
| **Sync the two sites** | run `syncwp` (no args) on the workstation — additive both ways, never deletes; see AGENTS.md §2b |

## Final state (all 5 phases done 2026-12-18)
- Site: `https://nerezi.ris.mk` — WP 7.2 / PHP 8.3 / MySQL 8.0 / Maria-free modern stack, https clean
  (LAN-fenced; legacy `nerezi.duckdns.org` still serves the same site).
- SSO: login redirects to `https://sso.ris.mk` (realm `ris`, client `wordpress-nerezi`);
  break-glass local form: `https://nerezi.ris.mk/wp-login.php?jovanlocal`.
  Local admin `jovan`, fallback password: `~/wp-local-fallback-jovan-nerezi.txt` on asusP5B (0600).
- Family accounts (astef, ivan) keep local passwords — unchanged (SSO only for realm users).
- Posts: 18 of the 20 agreed posts migrated to `https://ris.mk` with original dates
  (2 skipped: already re-posted there — see AGENTS.md Phase 4); zero content loss on either site.
- Rollback anchors: asusP5B `~/dockerapp/wordpress/Backup/20261218-pre*` (+ old mysql volume),
  new_word `~/backups-pre-merge/ris-pre-merge.sql`.
- Content parity: both sites carry the same ~6.8k posts + 2.2k media (nerezi = full mirror of
  ris.mk incl. its own originals; look = gridsby with ris.mk menus/widgets). After posting on the
  other site during an outage, run `syncwp` from the workstation to reconcile (never deletes).

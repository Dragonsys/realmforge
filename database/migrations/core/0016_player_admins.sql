-- Core: players as admins (docs/CORE_SPEC.md#admin-sign-in). admin_role is NULL for an ordinary player; 'moderator',
-- 'gamemaster' or 'admin' lets the player into the admin panel with that role's pages (Core\AdminRoles). Only a
-- server-password admin session sets it, and each change is a row in admin_log (action player.role). A banned or locked
-- player keeps the role but cannot get in. The server password stays as the fallback way in, as a full administrator.
ALTER TABLE users
    ADD COLUMN admin_role VARCHAR(16) NULL;

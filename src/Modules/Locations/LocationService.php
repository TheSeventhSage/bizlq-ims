<?php
declare(strict_types=1);

namespace Ims\Modules\Locations;

use Bizlq\Core\Database;
use Bizlq\Core\Kernel\Context;
use Ims\Modules\Platform\Audit;

// The location list of one business; every business has one Main.
final class LocationService
{
    // Idempotent: creates the Main location when a business has none.
    public static function ensureMain(int $businessId, string $name = 'Main'): int
    {
        $id = Database::fetchValue('SELECT id FROM locations WHERE tenant_id = ? AND is_main = 1 ORDER BY id LIMIT 1', [$businessId]);
        if ($id !== false) return (int)$id;
        Database::query('INSERT INTO locations (tenant_id, name, is_main, is_active) VALUES (?, ?, 1, 1)', [$businessId, $name]);
        return (int)Database::lastInsertId();
    }

    /** @return list<array> locations with the stock they hold and transfers that touch them */
    public function all(Context $ctx): array
    {
        $tid = $ctx->requireBusiness();
        return Database::fetchAll(
            'SELECT l.*, COALESCE((SELECT SUM(s.quantity) FROM stock_by_location s WHERE s.location_id = l.id AND s.tenant_id = l.tenant_id), 0) AS held,
                    (SELECT COUNT(*) FROM stock_transfers t WHERE t.tenant_id = l.tenant_id AND (t.from_location_id = l.id OR t.to_location_id = l.id)) AS transfers
             FROM locations l WHERE l.tenant_id = ? ORDER BY l.is_main DESC, l.name', [$tid]);
    }

    /** @return array{0:bool,1:string} */
    public function save(Context $ctx, ?int $id, string $name, string $address, bool $active, string $ip = ''): array
    {
        $ctx->authorize('locations.manage');
        $tid = $ctx->requireBusiness();
        $name = trim($name);
        $address = trim($address);
        if ($name === '' || mb_strlen($name) > 120) return [false, 'Give the location a name (up to 120 characters).'];
        if (mb_strlen($address) > 255) return [false, 'The address can be up to 255 characters.'];
        $clash = (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE tenant_id = ? AND name = ? AND id <> ?', [$tid, $name, $id ?? 0]);
        if ($clash) return [false, 'Another location already uses that name.'];
        $old = $id !== null ? Database::fetchOne('SELECT * FROM locations WHERE id = ? AND tenant_id = ?', [$id, $tid]) : null;
        if ($id !== null && !$old) return [false, 'That location does not exist.'];
        // The Main location is always active.
        $isActive = ($old && (int)$old['is_main'] === 1) ? 1 : ($active ? 1 : 0);
        Database::transaction(function () use ($ctx, $tid, $id, $old, $name, $address, $isActive, $ip) {
            $after = ['name' => $name, 'address' => $address ?: null, 'is_active' => $isActive];
            if ($id === null) {
                Database::query('INSERT INTO locations (tenant_id, name, is_main, address, is_active) VALUES (?, ?, 0, ?, ?)', [$tid, $name, $address ?: null, $isActive]);
                Audit::record($ctx, 'location.create', 'location', (int)Database::lastInsertId(), null, $after, $ip);
            } else {
                Database::query('UPDATE locations SET name = ?, address = ?, is_active = ? WHERE id = ? AND tenant_id = ?', [$name, $address ?: null, $isActive, $id, $tid]);
                Audit::record($ctx, 'location.update', 'location', $id, array_intersect_key($old, $after), $after, $ip);
            }
        }, retry: true);
        return [true, ''];
    }

    /** @return array{0:bool,1:string} */
    public function delete(Context $ctx, int $id, string $ip = ''): array
    {
        $ctx->authorize('locations.manage');
        $tid = $ctx->requireBusiness();
        $loc = Database::fetchOne('SELECT * FROM locations WHERE id = ? AND tenant_id = ?', [$id, $tid]);
        if (!$loc) return [false, 'That location does not exist.'];
        if ((int)$loc['is_main'] === 1) return [false, 'The Main location cannot be deleted.'];
        return Database::transaction(function () use ($ctx, $id, $tid, $loc, $ip) {
            // Checked under a lock so a transfer cannot slip in meanwhile.
            Database::fetchOne('SELECT id FROM locations WHERE id = ? FOR UPDATE', [$id]);
            $held = (float)Database::fetchValue('SELECT COALESCE(SUM(quantity), 0) FROM stock_by_location WHERE location_id = ? AND tenant_id = ?', [$id, $tid]);
            if ($held > 0.0001) return [false, 'This location still holds stock. Transfer it out first.'];
            $used = (int)Database::fetchValue('SELECT COUNT(*) FROM stock_transfers WHERE tenant_id = ? AND (from_location_id = ? OR to_location_id = ?)', [$tid, $id, $id]);
            if ($used > 0) return [false, 'This location has transfer history; switch it off instead.'];
            Database::query('DELETE FROM stock_by_location WHERE location_id = ? AND tenant_id = ?', [$id, $tid]);
            Database::query('DELETE FROM user_locations WHERE location_id = ? AND tenant_id = ?', [$id, $tid]);
            Database::query('DELETE FROM locations WHERE id = ? AND tenant_id = ?', [$id, $tid]);
            Audit::record($ctx, 'location.delete', 'location', $id, ['name' => $loc['name'], 'address' => $loc['address']], null, $ip);
            return [true, ''];
        }, retry: true);
    }
}

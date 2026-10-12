<?php
/**
 * The shared BIZLQ core package (vendor/bizlq/core, see core.lock for the pinned version) and the global
 * names this app has always used for it. Existing code keeps calling Money::..., Phone::... and
 * Integration::...; the implementations now live in the core, shared with the other BIZLQ apps.
 *
 * To upgrade the core: in the bizlq-core repository, `php bin/update-core.php <path to this app>`, run the
 * gates, commit vendor/bizlq/core and core.lock.
 */
require_once __DIR__ . '/../../vendor/bizlq/core/autoload.php';

class_alias(\Bizlq\Core\Money::class, 'Money');
class_alias(\Bizlq\Core\Phone::class, 'Phone');
class_alias(\Bizlq\Core\Integration::class, 'Integration');
class_alias(\Bizlq\Core\Database::class, 'Database');

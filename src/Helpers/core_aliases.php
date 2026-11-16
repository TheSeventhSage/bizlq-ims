<?php
// The shared core in ../core, plus the short global names.
require_once __DIR__ . '/../../../core/autoload.php';

class_alias(\Bizlq\Core\Money::class, 'Money');
class_alias(\Bizlq\Core\Phone::class, 'Phone');
class_alias(\Bizlq\Core\Integration::class, 'Integration');
class_alias(\Bizlq\Core\Database::class, 'Database');

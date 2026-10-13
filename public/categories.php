<?php
// Moved to the Catalog module at /categories.
require_once __DIR__ . '/../src/load.php';
$id = (int)($_POST['id'] ?? 0);
$act = (string)($_POST['action'] ?? '');
Ims\Kernel\Moved::to(($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $id > 0 && in_array($act, ['update', 'delete'], true) ? "/categories/{$id}" . ($act === 'delete' ? '/delete' : '') : '/categories');

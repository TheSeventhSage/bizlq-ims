<?php
// Moved to the Catalog module at /products.
require_once __DIR__ . '/../src/load.php';
$id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string)($_POST['action'] ?? '');
    Ims\Kernel\Moved::to(match (true) { $act === 'delete' && $id > 0 => "/products/{$id}/delete", $act === 'update' && $id > 0 => "/products/{$id}", default => '/products' });
}
$q = array_intersect_key($_GET, array_flip(['search', 'category_id', 'sort', 'dir', 'page']));
if (isset($_GET['export'])) Ims\Kernel\Moved::to('/products/export', $q);
Ims\Kernel\Moved::to(match ($_GET['action'] ?? '') { 'create' => '/products/new', 'edit' => $id > 0 ? "/products/{$id}/edit" : '/products', default => '/products' }, ($_GET['action'] ?? '') === '' ? $q : []);

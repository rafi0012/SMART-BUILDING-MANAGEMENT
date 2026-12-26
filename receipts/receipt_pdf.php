<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/pdf_helper.php';
require_role(['admin', 'tenant']);

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$receiptId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($receiptId <= 0) {
    http_response_code(404);
    exit('Receipt not found.');
}

$sql = 'SELECT r.*, p.bill_type, p.payment_method, p.transaction_id, p.payment_date, p.notes,
               b.name AS building_name, b.address AS building_address, b.city AS building_city, b.contact_phone AS building_phone,
               u.name AS tenant_name, u.phone AS tenant_phone,
               un.unit_number,
               rb.bill_month AS rent_month, rb.bill_year AS rent_year,
               ub.bill_month AS util_month, ub.bill_year AS util_year, ub.utility_category
        FROM receipts r
        INNER JOIN payments p ON p.id = r.payment_id
        INNER JOIN buildings b ON b.id = r.building_id
        INNER JOIN tenants t ON t.id = r.tenant_id
        INNER JOIN users u ON u.id = t.user_id
        LEFT JOIN units un ON un.id = t.unit_id
        LEFT JOIN rent_bills rb ON rb.id = p.rent_bill_id
        LEFT JOIN utility_bills ub ON ub.id = p.utility_bill_id
        WHERE r.id = :rid AND r.building_id = :bid';

$params = [':rid' => $receiptId, ':bid' => $buildingId];
if ($user['role'] === 'tenant') {
    $sql .= ' AND r.tenant_id = :tid';
    $params[':tid'] = (int)$user['tenant_id'];
}
$sql .= ' LIMIT 1';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$receipt = $stmt->fetch();

if (!$receipt) {
    http_response_code(403);
    exit('Access denied: Receipt not found or unauthorized.');
}

$billLabel = $receipt['bill_type'] === 'rent' ? 'Monthly Rent Bill' : ($receipt['utility_category'] ?: 'Utility Bill');
$billPeriod = $receipt['bill_type'] === 'rent'
    ? ($receipt['rent_month'] ? format_billing_period((int)$receipt['rent_month'], (int)$receipt['rent_year']) : '-')
    : ($receipt['util_month'] ? format_billing_period((int)$receipt['util_month'], (int)$receipt['util_year']) : '-');

output_receipt_pdf([
    'receipt_number'   => $receipt['receipt_number'],
    'building_name'    => $receipt['building_name'],
    'building_address' => trim(($receipt['building_address'] ?? '') . ', ' . ($receipt['building_city'] ?? ''), ', '),
    'building_phone'   => $receipt['building_phone'] ?? '',
    'tenant_name'      => $receipt['tenant_name'],
    'tenant_phone'     => $receipt['tenant_phone'] ?? '',
    'unit_number'      => $receipt['unit_number'] ?? '-',
    'bill_label'       => $billLabel,
    'bill_period'      => $billPeriod,
    'payment_date'     => format_date($receipt['payment_date']),
    'payment_method'   => payment_method_label($receipt['payment_method']),
    'transaction_id'   => $receipt['transaction_id'] ?? '',
    'amount'           => format_money($receipt['amount']),
    'issued_at'        => format_date($receipt['issued_at'], 'd M Y, h:i A'),
    'notes'            => $receipt['notes'] ?? '',
], $receipt['receipt_number'] . '.pdf');

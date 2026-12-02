<?php

declare(strict_types=1);

$row = [
    'phone' => '0612345678',
    'intl' => '+237612345678',
    'zip' => '00100',
    'price' => '19.90',
    'id' => '1042',
];

// The id is a real number. The phone, the zip and the price are not.
$row['id'] = (int) $row['id'];

echo json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;

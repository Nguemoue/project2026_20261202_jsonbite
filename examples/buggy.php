<?php

declare(strict_types=1);

function ship(array $row): string
{
    return json_encode($row, JSON_NUMERIC_CHECK);
}

$phone = ['phone' => '0612345678'];
echo ship($phone), PHP_EOL;
echo json_encode($phone, JSON_UNESCAPED_UNICODE | JSON_NUMERIC_CHECK), PHP_EOL;
echo json_encode(['intl' => '+237612345678'], \JSON_NUMERIC_CHECK), PHP_EOL;

$flags = JSON_NUMERIC_CHECK | JSON_THROW_ON_ERROR;
echo json_encode(['zip' => '00100'], $flags), PHP_EOL;
echo json_encode(['sku' => '00042'], 32), PHP_EOL;
echo json_encode(['price' => '19.90'], 32 | 256), PHP_EOL;
echo json_encode(['extra' => '00007'], flags: (32)), PHP_EOL;
echo json_encode(['ok' => '0612'], JSON_NUMERIC_CHECK); // jsonbite:ignore
echo 'remember: JSON_NUMERIC_CHECK is only a word here', PHP_EOL;

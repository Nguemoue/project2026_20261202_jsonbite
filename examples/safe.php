<?php

declare(strict_types=1);

function jsonbite_examples_not_run(): void
{
    $obj = new class {
        public function json_encode(mixed $value, int $flags = 0): string
        {
            return '{}';
        }

        public function run(): void
        {
            $this->json_encode(['phone' => '0612345678'], 32);
            self::json_encode(['phone' => '0612345678'], 32);
        }
    };
    unset($obj);
}

echo json_encode(['phone' => '0612345678'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
echo json_encode(['price' => '19.90'], JSON_PRESERVE_ZERO_FRACTION), PHP_EOL;

// JSON_NUMERIC_CHECK stays a comment on this line.
echo 'JSON_NUMERIC_CHECK', PHP_EOL;

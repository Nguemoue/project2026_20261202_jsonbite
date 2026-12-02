<?php

declare(strict_types=1);

function encode(array $row, int $flags): string
{
    return json_encode($row, $flags);
}

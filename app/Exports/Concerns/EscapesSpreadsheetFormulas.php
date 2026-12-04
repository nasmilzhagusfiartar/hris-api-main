<?php

namespace App\Exports\Concerns;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * Neutralizes CSV/Excel Formula Injection (DDE / CWE-1236) by escaping any string cell
 * starting with =, +, -, @, tab (\t), or carriage return (\r) as an explicit text string
 * prefixed with a single quote ('). Numeric int/float cells remain untouched.
 */
trait EscapesSpreadsheetFormulas
{
    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value) && preg_match('/^[\t\r=+\-@]/', $value) === 1) {
            $cell->setValueExplicit("'".$value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}

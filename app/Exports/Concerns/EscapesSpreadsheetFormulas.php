<?php

namespace App\Exports\Concerns;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * Neutralizes CSV/Excel Formula Injection (DDE / CWE-1236) while keeping cell display clean:
 * Any string cell starting with =, +, -, @, tab (\t), or carriage return (\r) is stored
 * explicitly as DataType::TYPE_STRING (never TYPE_FORMULA) with Excel's quotePrefix style
 * flag enabled so no literal leading single quote (') clutters values like "-" or "+62812...".
 */
trait EscapesSpreadsheetFormulas
{
    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value) && preg_match('/^[\t\r=+\-@]/', $value) === 1) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);
            $cell->getStyle()->setQuotePrefix(true);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}

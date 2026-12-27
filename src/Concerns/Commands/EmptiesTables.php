<?php

declare(strict_types=1);

namespace Kraite\Core\Concerns\Commands;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The one way for a command to empty tables. Exchange positions and orders
 * may be live while a command runs, so emptying the local record of them is
 * refused outside development.
 */
trait EmptiesTables
{
    protected function refusesToEmptyTables(string $option = '--clean'): bool
    {
        if (app()->environment(['local', 'testing'])) {
            return false;
        }

        $this->error(sprintf(
            '%s refused: current environment is "%s". It empties tables and only runs in local or testing.',
            $option,
            app()->environment(),
        ));

        return true;
    }

    /**
     * @param  list<string>  $tables
     * @param  Closure(): mixed|null  $alongside  further clean-up while relationship checks are off
     */
    protected function emptyTables(array $tables, ?Closure $alongside = null): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0;');

        try {
            foreach ($tables as $table) {
                DB::table($table)->truncate();
            }

            if ($alongside !== null) {
                $alongside();
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1;');
        }
    }
}

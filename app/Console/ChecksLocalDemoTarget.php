<?php

namespace App\Console;

use Illuminate\Support\Facades\DB;

trait ChecksLocalDemoTarget
{
    private function hasReviewedLocalTarget(): bool
    {
        if (! app()->environment('local') || DB::getDriverName() !== 'mysql'
            || DB::connection()->getConfig('host') !== '127.0.0.1'
            || DB::connection()->getConfig('database') !== 'cics_reservation') {
            $this->error('This bootstrap requires the reviewed local cics_reservation MySQL target.');

            return false;
        }
        $identity = DB::selectOne('SELECT DATABASE() AS database_name, CURRENT_USER() AS database_account');
        if ($identity->database_name !== 'cics_reservation' || $identity->database_account !== 'cics_app@localhost') {
            $this->error('The actual database/account does not match the reviewed local target.');

            return false;
        }

        return true;
    }
}

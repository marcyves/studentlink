<?php

namespace App\Console;

use App\Support\PhpUploadLimits;
use Illuminate\Foundation\Console\ServeCommand as BaseServeCommand;

class ServeCommand extends BaseServeCommand
{
    /**
     * The built-in server does not read public/.user.ini. Pass the upload
     * limits on the child PHP process so `php artisan serve` accepts the
     * same files as PHP-FPM.
     *
     * @return array<int, string>
     */
    protected function serverCommand()
    {
        $command = parent::serverCommand();

        array_splice($command, 1, 0, PhpUploadLimits::serverDirectives());

        return $command;
    }
}

<?php

namespace Tests\Feature;

use App\Console\ServeCommand;
use App\Support\PhpUploadLimits;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\ServeCommand as FrameworkServeCommand;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Console\Input\ArrayInput;
use Tests\TestCase;

class PhpUploadLimitsTest extends TestCase
{
    public function test_shipped_php_limits_accept_the_largest_application_upload(): void
    {
        $upload = PhpUploadLimits::iniBytes(PhpUploadLimits::UPLOAD_MAX);
        $post = PhpUploadLimits::iniBytes(PhpUploadLimits::POST_MAX);

        $this->assertGreaterThan(2 * 1024 * 1024, $upload);
        $this->assertGreaterThanOrEqual(PhpUploadLimits::minimumBytes(), $upload);
        $this->assertGreaterThanOrEqual($upload, $post);

        $userIni = (string) file_get_contents(public_path('.user.ini'));
        $htaccess = (string) file_get_contents(public_path('.htaccess'));

        $this->assertStringContainsString('upload_max_filesize = '.PhpUploadLimits::UPLOAD_MAX, $userIni);
        $this->assertStringContainsString('post_max_size = '.PhpUploadLimits::POST_MAX, $userIni);
        $this->assertStringContainsString('php_value upload_max_filesize '.PhpUploadLimits::UPLOAD_MAX, $htaccess);
        $this->assertStringContainsString('php_value post_max_size '.PhpUploadLimits::POST_MAX, $htaccess);
    }

    public function test_artisan_serve_passes_the_upload_limits_to_php(): void
    {
        $this->app->make(Kernel::class)->call('list', ['--raw' => true]);

        $command = $this->app->make(FrameworkServeCommand::class);
        $this->assertInstanceOf(ServeCommand::class, $command);

        $input = new ArrayInput([
            '--host' => '127.0.0.1',
            '--port' => '8123',
        ]);
        $input->bind($command->getDefinition());

        $inputProperty = new ReflectionProperty($command, 'input');
        $inputProperty->setValue($command, $input);

        $serverCommand = new ReflectionMethod($command, 'serverCommand');
        $argv = $serverCommand->invoke($command);

        $this->assertSame(PhpUploadLimits::serverDirectives(), array_slice($argv, 1, 4));
    }
}

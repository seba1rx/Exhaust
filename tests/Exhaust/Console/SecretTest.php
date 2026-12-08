<?php

declare(strict_types=1);

namespace tests\Exhaust\Console;

use Exhaust\Console\Command;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Command that asks for a password and keeps it */
final class AskPassword extends Command
{
    public ?string $got = null;

    protected function handle(): int
    {
        $this->got = $this->secret('Password');
        return self::SUCCESS;
    }
}

final class SecretTest extends TestCase
{
    public function test_secret_reads_a_line_without_writing_it(): void
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, "hunter2 \n");
        rewind($stream);
        $input = new ArrayInput([]);
        $input->setStream($stream);
        $output = new BufferedOutput();
        $command = new AskPassword();

        $command->execute($input, $output);

        $this->assertSame('hunter2 ', $command->got, 'a password keeps its spaces');
        $written = $output->fetch();
        $this->assertStringContainsString('Password', $written);
        $this->assertStringNotContainsString('hunter2', $written);
    }

    public function test_secret_is_null_without_interaction(): void
    {
        $input = new ArrayInput([]);
        $input->setInteractive(false);
        $command = new AskPassword();

        $command->execute($input, new BufferedOutput());

        $this->assertNull($command->got);
    }
}

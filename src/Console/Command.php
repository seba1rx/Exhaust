<?php

declare(strict_types=1);

namespace Exhaust\Console;

use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
 * Base class for console commands run with `php bin/engeen <name>`.
 *
 *   final class RefreshTokens extends Command
 *   {
 *       public string $signature = 'tokens:refresh [store] [--force]';
 *       public string $description = 'Refreshes the OAuth tokens about to expire';
 *       public array $help = ['store' => 'Only this store id', '--force' => 'Refresh even if not expiring'];
 *
 *       protected function handle(): int
 *       {
 *           $store = $this->argument('store');
 *           $this->info('Done');
 *           return self::SUCCESS;
 *       }
 *   }
 *
 * The signature uses Silly's expression syntax: `name arg [optionalArg] [arrayArg]* [--flag] [--opt=]`.
 */
abstract class Command
{
    /** Exit code for success */
    public const SUCCESS = 0;

    /** Exit code for failure */
    public const FAILURE = 1;

    /**
     * Command name and its arguments/options, e.g. 'queue:work [--queue=]'
     * @var string
     */
    public string $signature = '';

    /**
     * One-line description shown in the command list
     * @var string
     */
    public string $description = '';

    /**
     * Descriptions of arguments and options, keyed as in the signature ('name', '--opt')
     * @var array<string, string>
     */
    public array $help = [];

    /**
     * Default values of arguments/options
     * @var array<string, mixed>
     */
    public array $defaults = [];

    /**
     * Input of the running invocation
     * @var InputInterface
     */
    protected InputInterface $input;

    /**
     * Output of the running invocation
     * @var OutputInterface
     */
    protected OutputInterface $output;

    /**
     * Runs the command logic.
     *
     * @return int exit code (self::SUCCESS / self::FAILURE)
     */
    abstract protected function handle(): int;

    /**
     * Returns the command name (first word of the signature).
     *
     * @return string
     */
    public function name(): string
    {
        return strtok(trim($this->signature), ' ') ?: '';
    }

    /**
     * Entry point used by the Kernel.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int exit code
     */
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->input = $input;
        $this->output = $output;
        return $this->handle();
    }

    /**
     * Returns an argument value.
     *
     * @param string $name
     * @return mixed
     */
    protected function argument(string $name): mixed
    {
        return $this->input->getArgument($name);
    }

    /**
     * Returns an option value (true/false for flags).
     *
     * @param string $name without the leading dashes
     * @return mixed
     */
    protected function option(string $name): mixed
    {
        return $this->input->getOption($name);
    }

    /**
     * Asks for a password or token without showing what is typed; the terminal is restored also
     * when the command is interrupted.
     *
     * @param string $question e.g. 'Password'
     * @return string|null null when the command runs without interaction (-n)
     * @throws \Symfony\Component\Console\Exception\RuntimeException when the input can not be hidden
     */
    protected function secret(string $question): ?string
    {
        $hidden = (new Question($question . ': '))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false);
        $answer = (new QuestionHelper())->ask($this->input, $this->output, $hidden);

        return $answer === null ? null : rtrim((string) $answer, "\r\n");
    }

    /**
     * Writes a plain line.
     *
     * @param string $text
     * @return void the line is written to the output
     */
    protected function line(string $text = ''): void
    {
        $this->output->writeln($text);
    }

    /**
     * Writes a green line.
     *
     * @param string $text
     * @return void the line is written to the output
     */
    protected function info(string $text): void
    {
        $this->output->writeln("<info>{$text}</info>");
    }

    /**
     * Writes a yellow line.
     *
     * @param string $text
     * @return void the line is written to the output
     */
    protected function warn(string $text): void
    {
        $this->output->writeln("<comment>{$text}</comment>");
    }

    /**
     * Writes a red line.
     *
     * @param string $text
     * @return void the line is written to the output
     */
    protected function error(string $text): void
    {
        $this->output->writeln("<error>{$text}</error>");
    }

    /**
     * Writes a table.
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, mixed>> $rows
     * @return void the table is written to the output
     */
    protected function table(array $headers, array $rows): void
    {
        (new Table($this->output))->setHeaders($headers)->setRows($rows)->render();
    }
}

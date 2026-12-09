#!/usr/bin/env php
<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Dotenv\Exception\FormatException;

/*
 * Render the production env file from the template and the environment.
 *
 * The release workflow (.github/workflows/build.yml) gets the production
 * configuration from GitHub secrets and variables. This tool writes it into
 * the env file that tools/build-release.php compiles into the release.
 *
 * Usage:
 *   php tools/render-production-env.php [<template>] [<target>]
 *
 * Defaults: template deploy/.env.production.local.example, target
 * deploy/.env.production.local
 *
 * Every KEY=VALUE line of the template whose KEY is set and not empty in the
 * environment gets the value of the environment variable, in the quoting style
 * of the template line. A commented out KEY=VALUE line, an optional setting,
 * loses its "#" when its KEY is set. Other lines stay as they are. The target is written
 * with mode 0600 and overwritten without asking, so pass another target on a
 * machine that has a filled-in deploy/.env.production.local.
 *
 * Exit codes:
 *   0  file written
 *   1  template missing, or a value cannot be written as an env file value
 */

final class RenderProductionEnv
{
    private const USAGE = <<<'TXT'
        Render the production env file from a template and the environment.

        Usage:
          php tools/render-production-env.php [<template>] [<target>]

        Arguments:
          <template>  env file to copy (default: deploy/.env.production.local.example)
          <target>    file to write, mode 0600 (default: deploy/.env.production.local)

        Every KEY=VALUE line of the template whose KEY is set and not empty in
        the environment gets the value of the environment variable. A commented
        out KEY=VALUE line loses its "#" when its KEY is set.

        Options:
          -h, --help  show this help

        TXT;

    private const DEFAULT_TEMPLATE = 'deploy/.env.production.local.example';
    private const DEFAULT_TARGET = 'deploy/.env.production.local';

    /**
     * A KEY=VALUE line, with or without a leading "#" (a commented line is an
     * optional setting). The groups: indentation, "#", "export" and spaces, the
     * key, "=", the value, the line end.
     */
    private const ASSIGNMENT = '/^([ \t]*)(#?)([ \t]*(?:export[ \t]+)?)(_*[A-Z][A-Z0-9_]*)(=)([^\n]*?)(\r?\n|$)/mi';

    /** A value that needs no quotes: no whitespace and none of the characters that start a quote, a variable or a comment. */
    private const PLAIN_VALUE = '/^[^\s"\'\\\\$#]+$/D';

    /** A value that fits between single quotes: single quotes are the only character that cannot appear there. */
    private const SINGLE_QUOTED_VALUE = '/^[^\'\r\n]*$/D';

    /**
     * @param list<string> $args command line arguments without the script name
     */
    public static function main(array $args, string $root): int
    {
        if (\in_array('--help', $args, true) || \in_array('-h', $args, true)) {
            fwrite(STDOUT, self::USAGE);

            return 0;
        }
        if (\count($args) > 2) {
            fwrite(STDERR, 'render-production-env: expected at most two arguments, got '.\count($args).". Run with --help for the usage.\n");

            return 1;
        }

        $shownTarget = $args[1] ?? self::DEFAULT_TARGET;

        try {
            $projectDir = realpath($root);
            if ($projectDir === false) {
                throw new RenderException("Cannot resolve the project directory $root.");
            }
            // Symfony Dotenv parses the values, the same parser that reads the
            // file in tools/build-release.php. It comes from vendor/.
            if (!is_file($projectDir.'/vendor/autoload.php')) {
                throw new RenderException('vendor/autoload.php is missing. Run "composer install" first.');
            }
            require $projectDir.'/vendor/autoload.php';
            $names = self::render(
                self::absolutePath($projectDir, $args[0] ?? self::DEFAULT_TEMPLATE),
                self::absolutePath($projectDir, $shownTarget),
            );
        } catch (\Throwable $e) {
            fwrite(STDERR, 'render-production-env: '.self::describe($e)."\n");

            return 1;
        }

        $source = $names === []
            ? 'No value was set in the environment: the file is a copy of the template.'
            : 'Values from the environment: '.implode(', ', $names).'.';
        fwrite(STDOUT, "Production env rendered: $shownTarget\n  $source\n");

        return 0;
    }

    /** A path as given on the command line: absolute, or relative to the project directory. */
    private static function absolutePath(string $projectDir, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $projectDir.'/'.$path;
    }

    /**
     * Copies the template to the target, with the values of the environment.
     *
     * @return list<string> the keys whose value came from the environment, in file order
     */
    private static function render(string $template, string $target): array
    {
        $contents = self::readTemplate($template, $target);

        $names = [];
        $rendered = preg_replace_callback(self::ASSIGNMENT, static function (array $line) use (&$names): string {
            $value = getenv($line[4]);
            if ($value === false || $value === '') {
                return $line[0];
            }
            $names[] = $line[4];

            // The "#" is left out, so an optional setting becomes active.
            return $line[1].$line[3].$line[4].$line[5].self::quote($line[4], $value, $line[6]).$line[7];
        }, $contents);
        if ($rendered === null) {
            throw new RenderException("Cannot parse $template.");
        }
        if (file_put_contents($target, $rendered) === false || !chmod($target, 0600)) {
            throw new RenderException("Cannot write $target with mode 0600.");
        }

        return $names;
    }

    /** The text of the template, which must be a readable file other than the target. */
    private static function readTemplate(string $template, string $target): string
    {
        if (!is_file($template) || !is_readable($template)) {
            throw new RenderException("Cannot read $template. The template is part of the repository.");
        }
        if ($template === $target) {
            throw new RenderException('The target must not be the template itself.');
        }
        $contents = file_get_contents($template);
        if ($contents === false) {
            throw new RenderException("Cannot read $template.");
        }

        return $contents;
    }

    /**
     * The value in the quoting style of the template line. A style that cannot
     * express the value is skipped, so a value with a space ends up in quotes
     * even where the template has none.
     */
    private static function quote(string $name, string $value, string $templateValue): string
    {
        $preferred = match (true) {
            str_starts_with($templateValue, '"') => 'double',
            str_starts_with($templateValue, "'") => 'single',
            default => 'plain',
        };
        foreach (array_unique([$preferred, 'double', 'single', 'plain']) as $style) {
            $form = self::form($value, $style);
            if ($form !== null && self::readsBack($name, $form, $value)) {
                return $form;
            }
        }

        throw new RenderException("The value of $name cannot be written as an env file value.");
    }

    /** The value in the given style, or null when the style cannot express it. */
    private static function form(string $value, string $style): ?string
    {
        return match ($style) {
            'plain' => preg_match(self::PLAIN_VALUE, $value) === 1 ? $value : null,
            'double' => '"'.str_replace(['\\', '"', '$', "\r", "\n"], ['\\\\', '\\"', '\$', '\r', '\n'], $value).'"',
            default => preg_match(self::SINGLE_QUOTED_VALUE, $value) === 1 ? "'".$value."'" : null,
        };
    }

    /**
     * Whether Symfony Dotenv reads the form back as the value. It does not for
     * every combination of backslashes, so the form is checked, not assumed.
     */
    private static function readsBack(string $name, string $form, string $value): bool
    {
        try {
            $parsed = (new Dotenv())->parse($name.'='.$form."\n");
        } catch (FormatException) {
            return false;
        }

        return ($parsed[$name] ?? null) === $value;
    }

    private static function describe(\Throwable $e): string
    {
        return $e instanceof RenderException ? $e->getMessage() : $e::class.': '.$e->getMessage();
    }
}

final class RenderException extends \RuntimeException
{
}

exit(RenderProductionEnv::main(array_slice($argv, 1), dirname(__DIR__)));

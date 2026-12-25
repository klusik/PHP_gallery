<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/migration_definitions.php
 * Module Type: Core Module
 *
 * Purpose:
 *   Defines and validates the shared database migration file contract.
 *
 * Responsibilities:
 *   - Keep the normal application runner and first-run installer consistent
 *   - Accept historical list-of-SQL migrations without modification
 *   - Support current migrations with SQL statements and an optional PHP repair callback
 *   - Reject malformed migration files before recording their versions
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Prefer small, readable changes over broad rewrites.
 *
 * Last Updated:
 *   2026-07-12
 */

declare(strict_types=1);

namespace Gallery\Core;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Discover migration files in deterministic filename order.
 *
 * @param string $migrationPath Migration directory path.
 * @return array<int,string> Sorted absolute migration file paths.
 */
function discover_migration_files(string $migrationPath): array
{
    $files = glob(rtrim($migrationPath, '/\\') . '/*.php') ?: [];
    sort($files, SORT_STRING);
    return array_values($files);
}

/**
 * Return migration files whose versions are not present in schema_migrations.
 *
 * Applied versions without a corresponding current file are intentionally
 * ignored. This preserves upgrade consistency after obsolete implementation
 * migrations are removed from the release while their audit rows remain in the
 * database.
 *
 * @param array<int,string> $files Current migration file paths.
 * @param array<int,string> $appliedVersions Applied migration version names.
 * @return array<int,string> Pending migration file paths.
 */
function pending_migration_files(array $files, array $appliedVersions): array
{
    $applied = array_fill_keys(array_map('strval', $appliedVersions), true);
    return array_values(array_filter(
        $files,
        static fn(string $file): bool => !isset(
            $applied[basename($file, '.php')],
        ),
    ));
}

/**
 * Return true when an array uses consecutive integer keys beginning at zero.
 *
 * PHP Gallery requires PHP 8.1 or newer. Keeping this list-shape helper local
 * to the migration subsystem keeps migration definition validation explicit and
 * independent of other runtime helpers.
 *
 * @param array<mixed> $value Array value.
 * @return bool True when the array is a list.
 */
function migration_array_is_list(array $value): bool
{
    $expectedKey = 0;
    foreach ($value as $key => $_item) {
        if ($key !== $expectedKey) {
            return false;
        }
        $expectedKey++;
    }
    return true;
}

/**
 * Load and validate one migration definition.
 *
 * Historical migrations return a simple list of SQL strings. Current migrations
 * may additionally return an associative definition with `statements` and an
 * optional `after` callable for deterministic PHP data repairs. The callable is
 * executed before schema_migrations is updated, so a failure remains retryable.
 *
 * @param string $file Migration file path.
 * @return array{statements: array<int,string>, after: callable|null} Validated definition.
 */
function load_migration_definition(string $file): array
{
    $definition = require $file;
    if (!is_array($definition)) {
        throw new RuntimeException(
            'Migration ' . basename($file) . ' must return an array.',
        );
    }

    if (migration_array_is_list($definition)) {
        $statements = $definition;
        $after = null;
    } else {
        $unknownKeys = array_diff(
            array_keys($definition),
            ['statements', 'after'],
        );
        if ($unknownKeys !== []) {
            throw new RuntimeException(
                'Migration '
                    . basename($file)
                    . ' contains unsupported keys: '
                    . implode(', ', $unknownKeys)
                    . '.',
            );
        }
        $statements = $definition['statements'] ?? [];
        $after = $definition['after'] ?? null;
    }

    if (!is_array($statements) || !migration_array_is_list($statements)) {
        throw new RuntimeException(
            'Migration ' . basename($file) . ' statements must be a list.',
        );
    }
    foreach ($statements as $index => $statement) {
        if (!is_string($statement) || trim($statement) === '') {
            throw new RuntimeException(
                'Migration '
                    . basename($file)
                    . ' statement '
                    . ((int) $index + 1)
                    . ' must be a non-empty SQL string.',
            );
        }
    }
    if ($after !== null && !is_callable($after)) {
        throw new RuntimeException(
            'Migration ' . basename($file) . ' after value must be callable.',
        );
    }

    return [
        'statements' => array_values($statements),
        'after' => $after,
    ];
}

/**
 * Load and validate all pending migration definitions before execution starts.
 *
 * Preflight validation prevents a malformed later migration from being
 * discovered only after earlier pending migrations have already modified the
 * database. Definitions are returned by their absolute file path so both the
 * normal updater and installer execute the exact preflighted values.
 *
 * @param array<int,string> $files Migration file paths.
 * @return array<string,array{statements: array<int,string>, after: callable|null}> Definitions keyed by file path.
 */
function load_migration_definitions(array $files): array
{
    $definitions = [];
    foreach ($files as $file) {
        if (
            !is_string($file)
            || $file === ''
            || !is_file($file)
            || !is_readable($file)
        ) {
            throw new RuntimeException('Migration file is missing or unreadable: '
                . (string) $file);
        }
        $definitions[$file] = load_migration_definition($file);
    }
    return $definitions;
}

/**
 * Return true when an exception is a duplicate object error from idempotent DDL.
 *
 * @param PDOException $exception Exception value.
 * @return bool True when the condition matches.
 */
function migration_duplicate_ddl_error(PDOException $exception): bool
{
    // $driverCode stores an intermediate value used by the surrounding gallery workflow.
    $driverCode = (int) ($exception->errorInfo[1] ?? $exception->getCode());
    if (in_array($driverCode, [1050, 1060, 1061, 1826], true)) {
        return true;
    }

    // $message stores an intermediate value used by the surrounding gallery workflow.
    $message = $exception->getMessage();
    return (
        str_contains($message, 'already exists')
            || str_contains($message, 'Duplicate column name')
            || str_contains($message, 'Duplicate key name')
            || str_contains($message, 'Duplicate foreign key constraint name')
            || str_contains($message, 'errno: 121')
    );
}

/**
 * Execute a migration statement on the supplied connection.
 *
 * @param PDO $pdo Database connection.
 * @param string $statement SQL statement.
 * @return ?int Null on execution without an exception, or the database error
 *              code when a recognized duplicate object was replayed.
 * @throws PDOException When the exception is outside the duplicate DDL policy.
 */
function execute_migration_statement(PDO $pdo, string $statement): ?int
{
    try {
        $pdo->exec($statement);
    } catch (PDOException $exception) {
        if (!migration_duplicate_ddl_error($exception)) {
            throw $exception;
        }

        return (int) ($exception->errorInfo[1] ?? $exception->getCode());
    }

    return null;
}

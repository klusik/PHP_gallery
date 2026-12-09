<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/gallery_edit_writer_guards_test.php
 * Module Type: Regression Test
 * Purpose: Verify the complete gallery filesystem-writer guard inventory without a database.
 * Responsibilities:
 *   - Require ownership before use-case reads and target filesystem effects
 *   - Exercise the actual wrapper source through returns, failures and lock refusal
 *   - Keep split-module readers and global-before-pair lock ordering explicit
 * Author: Rudolf Klusal
 * Contact: https://github.com/klusik
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

require_once __DIR__ . '/support/module_source.php';
require_once __DIR__ . '/support/gallery_edit_writer_source.php';
require_once __DIR__ . '/support/php_source.php';
require_once __DIR__ . '/support/gallery_edit_writer_inventory.php';

$galleryMutationSource = module_source(
    dirname(__DIR__) . '/app/services/gallery_mutations.php',
);
$folderMoveControllerSource = file_get_contents(
    dirname(__DIR__) . '/app/controllers/admin_galleries_edit_actions.php',
);
gallery_writer_check(
    str_contains($galleryMutationSource, 'final class GalleryFolderMoveConflict')
        && substr_count(
            $galleryMutationSource,
            'throw new GalleryFolderMoveConflict(',
        ) === 3
        && str_contains(
            $galleryMutationSource,
            'Destination folder appeared on disk during the move.',
        )
        && str_contains(
            $galleryMutationSource,
            'if ($exception instanceof GalleryFolderMoveConflict && !$moved)',
        ),
    'Known catalog and disk target collisions, including a failed-race recheck, must have a distinct type.',
);
gallery_writer_check(
    is_string($folderMoveControllerSource)
        && ($conflictCatch = strpos(
            $folderMoveControllerSource,
            'instanceof GalleryFolderMoveConflict',
        )) !== false
        && ($failureLog = strpos(
            $folderMoveControllerSource,
            "admin_log_event(\n                    'error',\n                    'gallery.folder_move_failed'",
        )) !== false
        && $conflictCatch < $failureLog
        && str_contains(
            $folderMoveControllerSource,
            "t('admin.galleries.reorder_error_destination_exists')",
        ),
    'Expected target conflicts must get actionable feedback before error logging.',
);

// Constructors in separate class scopes are legal; namespace functions remain
// uniquely indexed. Class-name constants must not open a declaration scope.
$scopeFunctions = gallery_writer_functions('<?php
class FirstScope { public function __construct() {} }
class SecondScope { public function __construct() {} }
interface ScopeContract { public function __construct(); }
$type = FirstScope::class;
function namespace_probe(): void { $value = "{"; }
');
gallery_writer_check(array_keys($scopeFunctions) === ['namespace_probe'],
    'Class methods or ::class tokens corrupted namespace function extraction.');
try {
    gallery_writer_functions('<?php function duplicated() {} function duplicated() {}');
    throw new RuntimeException('Duplicate namespace functions were accepted.');
} catch (RuntimeException $scopeError) {
    gallery_writer_check($scopeError->getMessage() === 'Duplicate function: duplicated',
        'Source extraction must retain genuine duplicate-function rejection.');
}

/**
 * Exercise the exact public wrapper with local seams instead of production persistence.
 *
 * Replace the lease, reservation check and owned writer with local seams. The
 * real signature, try/finally, return and exception propagation run unchanged.
 * Upload's authority and post-store callbacks remain explicit fixture seams.
 *
 * @param string $name Public use-case name.
 * @param array{declaration:string,body:string,doc:string} $function Source under test.
 * @param string $returnType Declared result type.
 * @param bool $checksReservation Whether a linked create can block this writer.
 * @return void
 */
function gallery_writer_exercise(
    string $name,
    array $function,
    string $returnType,
    bool $checksReservation,
): void {
    $modes = [
        'return',
        'operation_failure',
        'acquire_failure',
        'release_failure',
    ];
    $isUpload = $name === 'store_uploaded_gallery_images';
    if ($isUpload) {
        $modes = array_merge($modes, [
            'return_no_callbacks',
            'authorization_refusal',
            'authorization_failure',
            'after_failure',
        ]);
    }
    if ($checksReservation) {
        $modes[] = 'reservation_failure';
    }
    foreach ($modes as $mode) {
        $events = [];
        $failure = new RuntimeException('fixture-' . $mode);
        $value = match ($returnType) {
            'array', '?array' => ['fixture_result' => true],
            'int' => 7,
            'string' => 'fixture-result',
            'void' => null,
            default => throw new RuntimeException('Uncovered wrapper return type: '
                . $name),
        };
        /**
         * Record acquisition and optionally refuse before the delegated writer runs.
         * @return string Fixture lease; acquisition-failure cases throw the exact injected exception.
         * @author Rudolf Klusal
         */
        $acquire = static function () use (&$events, $mode, $failure): string {
            $events[] = 'begin';
            if ($mode === 'acquire_failure') {
                throw $failure;
            }
            return 'fixture-lease';
        };
        /**
         * Stand in for the owned writer body with an immediate result or injected failure.
         * @param int|string|bool|array<array-key,mixed>|null ...$arguments Inert type-compatible inputs generated from the public wrapper signature.
         * @return int|string|array{fixture_result:bool}|null Sentinel matching the wrapper's native return type.
         * @author Rudolf Klusal
         */
        $operation = static function (mixed ...$arguments) use (
            &$events,
            $mode,
            $failure,
            $value,
        ): mixed {
            $events[] = 'operation';
            if ($mode === 'operation_failure') {
                throw $failure;
            }
            return $value;
        };
        /**
         * Verify release uses the acquired lease and optionally inject a cleanup failure.
         * @param string $lease Fixture lease expected from this exact acquisition.
         * @return void Records cleanup, then throws only in the release-failure case.
         * @author Rudolf Klusal
         */
        $release = static function (string $lease) use (
            &$events,
            $mode,
            $failure,
        ): void {
            gallery_writer_check(
                $lease === 'fixture-lease',
                'Released a different lease.',
            );
            $events[] = 'end';
            if ($mode === 'release_failure') {
                throw $failure;
            }
        };
        $reservationCheck = static function () use (
            &$events,
            $mode,
            $failure,
        ): void {
            $events[] = 'reservation';
            if ($mode === 'reservation_failure') {
                throw $failure;
            }
        };
        $declaration = str_replace(
            'function ' . $name,
            'static function',
            $function['declaration'],
        );
        $declaration = preg_replace(
            '/\)\s*:/',
            ') use ($acquire, $operation, $release, $reservationCheck):',
            $declaration,
            1,
        );
        $body = str_replace(
            [
                'gallery_edit_writer_begin()',
                'gallery_linked_reservation_assert_admin_write()',
                $name . '_owned(',
                'gallery_edit_writer_end(',
            ],
            ['$acquire()', '$reservationCheck()', '$operation(', '$release('],
            $function['body'],
        );
        $callable = eval('return ' . $declaration . ' ' . $body . ';');
        gallery_writer_check(
            $callable instanceof Closure,
            'Wrapper did not compile: ' . $name,
        );
        $arguments = gallery_edit_writer_fixture_arguments(
            new ReflectionFunction($callable),
        );
        if ($isUpload && $mode !== 'return_no_callbacks') {
            $arguments[3] = static function () use (
                &$events,
                $mode,
                $failure,
            ): bool {
                $events[] = 'authorize';
                if ($mode === 'authorization_failure') {
                    throw $failure;
                }
                return $mode !== 'authorization_refusal';
            };
            $arguments[4] = static function (array $stored) use (
                &$events,
                $mode,
                $failure,
                $value,
            ): void {
                gallery_writer_check(
                    $stored === $value,
                    'Post-store callback received a different result.',
                );
                $events[] = 'after';
                if ($mode === 'after_failure') {
                    throw $failure;
                }
            };
        }
        if ($isUpload) {
            $arguments[5] = false;
        }
        try {
            $actual = $callable(...$arguments);
            gallery_writer_check(
                in_array($mode, ['return', 'return_no_callbacks'], true)
                    && $actual === $value,
                'Changed wrapper result: ' . $name,
            );
        } catch (RuntimeException $exception) {
            gallery_writer_check(
                ($mode === 'authorization_refusal'
                    && $exception->getMessage() === 'Upload authority is unavailable.')
                    || (!in_array(
                        $mode,
                        ['return', 'return_no_callbacks', 'authorization_refusal'],
                        true,
                    ) && $exception === $failure),
                'Changed wrapper failure: ' . $name,
            );
        }
        if ($checksReservation) {
            $expectedEvents = match ($mode) {
                'acquire_failure' => ['begin'],
                'reservation_failure' => ['begin', 'reservation', 'end'],
                default => ['begin', 'reservation', 'operation', 'end'],
            };
        } elseif (!$isUpload || $mode === 'return_no_callbacks') {
            $expectedEvents = $mode === 'acquire_failure'
                ? ['begin']
                : ['begin', 'operation', 'end'];
        } else {
            $expectedEvents = match ($mode) {
                'acquire_failure' => ['begin'],
                'authorization_refusal', 'authorization_failure' =>
                    ['begin', 'authorize', 'end'],
                'operation_failure' =>
                    ['begin', 'authorize', 'operation', 'end'],
                default => ['begin', 'authorize', 'operation', 'after', 'end'],
            };
        }
        gallery_writer_check(
            $events === $expectedEvents,
            'Ownership lifetime failure: ' . $name . '/' . $mode,
        );
    }
}

// Every ordinary outer writer in the documented inventory, including the other
// implementation owners. Entry-point readers include their ordered part files.
$inventory = gallery_edit_writer_fixture_inventory();
// These wrappers can race a linked create. The reservation must be checked
// under the acquired writer lease, before any of their delegated effects.
$reservationGuardedWriters = [
    'move_gallery_subtrees_to_trash',
    'restore_gallery_trash_entry',
    'copy_gallery_images',
    'picture_manager_copy_gallery_subtrees',
];
$root = dirname(__DIR__) . '/app/services/';
$allFunctions = [];
$checked = 0;
foreach ($inventory as $module => $names) {
    $functions = gallery_writer_functions(module_source($root . $module));
    $allFunctions += $functions;
    foreach ($names as $name) {
        gallery_writer_check(
            isset($functions[$name], $functions[$name . '_owned']),
            'Missing guarded writer: ' . $name,
        );
        $function = $functions[$name];
        $returnTypeStart = strrpos($function['declaration'], ')');
        $returnType = $returnTypeStart === false
            ? ''
            : preg_replace(
                '/^:\s*|\s+/',
                '',
                trim(substr($function['declaration'], $returnTypeStart + 1)),
            );
        $arguments = [];
        foreach (token_get_all('<?php ' . $function['declaration']) as $token) {
            if (is_array($token) && $token[0] === T_VARIABLE) {
                $arguments[] = $token[1];
            }
        }
        $forwardedArguments = $arguments;
        if ($name === 'move_gallery_folder_to_parent') {
            // The wrapper leaves the owned transaction-completion flag at its default.
            $forwardedArguments[array_key_last($forwardedArguments)] =
                'numberTitleCollision: $numberTitleCollision';
        }
        $checksReservation = in_array($name, $reservationGuardedWriters, true);
        $expected =
            '{ $writerLock = gallery_edit_writer_begin(); try { '
            . ($checksReservation
                ? 'gallery_linked_reservation_assert_admin_write(); '
                : '')
            . ($returnType === 'void' ? '' : 'return ')
            . $name
            . '_owned('
            . implode(', ', $forwardedArguments)
            . '); } finally { gallery_edit_writer_end($writerLock); } }';
        if ($name === 'store_uploaded_gallery_images') {
            $expected = <<<'PHP'
{
    $writerLock = gallery_edit_writer_begin();
    try {
        if ($authorizeBeforeStore !== null && !$authorizeBeforeStore()) {
            throw new RuntimeException('Upload authority is unavailable.');
        }
        if ($requireFreshRegistration && ($verifyWriterOwnership === null
            || !$verifyWriterOwnership($writerLock))) {
            throw new RuntimeException('Upload ownership is unavailable.');
        }
        $stored = store_uploaded_gallery_images_owned(
            $galleryId, $entries, $renameOnUpload, $requireFreshRegistration,
        );
        if ($afterStore !== null) {
            $afterStore($stored);
        }
        if ($requireFreshRegistration && ($verifyWriterOwnership === null
            || !$verifyWriterOwnership($writerLock))) {
            throw new RuntimeException('Upload ownership is unavailable.');
        }
        return $stored;
    } finally {
        gallery_edit_writer_end($writerLock);
    }
}
PHP;
        }
        gallery_writer_check(
            php_source_contract_tokens('<?php ' . $function['body'])
                === php_source_contract_tokens('<?php ' . $expected),
            'Writer must acquire, check any reservation, delegate once and release: '
                . $name,
        );
        $owned = $functions[$name . '_owned'];
        if ($name === 'store_uploaded_gallery_images') {
            $publicSignature = <<<'PHP'
function store_uploaded_gallery_images(
    int $galleryId,
    array $entries,
    ?bool $renameOnUpload = null,
    ?callable $authorizeBeforeStore = null,
    ?callable $afterStore = null,
    bool $requireFreshRegistration = false,
    ?callable $verifyWriterOwnership = null,
): array
PHP;
            $ownedSignature = <<<'PHP'
function store_uploaded_gallery_images_owned(
    int $galleryId,
    array $entries,
    ?bool $renameOnUpload = null,
    bool $requireFreshRegistration = false,
): array
PHP;
            gallery_writer_check(
                php_source_contract_tokens('<?php ' . $function['declaration'])
                    === php_source_contract_tokens('<?php ' . $publicSignature)
                    && php_source_contract_tokens('<?php ' . $owned['declaration'])
                    === php_source_contract_tokens('<?php ' . $ownedSignature),
                'Upload writer or owned signature changed.',
            );
        } elseif ($name === 'move_gallery_folder_to_parent') {
            // Numbering is opt-in; deferred completion belongs to the owned primitive.
            $publicSignature = <<<'PHP'
function move_gallery_folder_to_parent(
    int $galleryId,
    ?int $parentId,
    ?string $folderName = null,
    bool $smartGalleryGraphPrevalidated = false,
    ?string $title = null,
    bool $numberTitleCollision = false,
): array
PHP;
            $ownedSignature = <<<'PHP'
function move_gallery_folder_to_parent_owned(
    int $galleryId,
    ?int $parentId,
    ?string $folderName = null,
    bool $smartGalleryGraphPrevalidated = false,
    ?string $title = null,
    bool $deferCompletion = false,
    bool $numberTitleCollision = false,
): array
PHP;
            gallery_writer_check(
                php_source_contract_tokens('<?php ' . $function['declaration'])
                    === php_source_contract_tokens('<?php ' . $publicSignature)
                    && php_source_contract_tokens('<?php ' . $owned['declaration'])
                    === php_source_contract_tokens('<?php ' . $ownedSignature),
                'Public move signature or owned deferred-completion default changed.',
            );
        } else {
            gallery_writer_check(
                php_source_contract_tokens('<?php ' . str_replace(
                    $name . '_owned',
                    $name,
                    $owned['declaration'],
                ))
                === php_source_contract_tokens('<?php ' . $function['declaration']),
                'Owned implementation changed the public signature: ' . $name,
            );
        }
        gallery_writer_check(
            str_contains($function['doc'], '@return')
                && str_contains($owned['doc'], '@return'),
            'Writer result documentation missing: ' . $name,
        );
        foreach ($arguments as $argument) {
            gallery_writer_check(
                ($name !== 'store_uploaded_gallery_images'
                    || str_contains($function['doc'], $argument))
                    && (($name === 'store_uploaded_gallery_images'
                        && in_array($argument, [
                            '$authorizeBeforeStore',
                            '$afterStore',
                            '$verifyWriterOwnership',
                        ], true)) || str_contains($owned['doc'], $argument)),
                'Owned parameter documentation missing: ' . $name,
            );
        }
        gallery_writer_exercise($name, $function, $returnType, $checksReservation);
        $checked++;
    }
}

// The journal owners additionally hold per-gallery locks. Read-only schema and
// immutable journal-ID checks may precede global ownership, but pair acquisition,
// recovery and every target effect must remain inside the global try/finally.
foreach ([
    'gallery_mutations.php' => 'move_gallery_images',
    'gallery_image_move_journal.php' => 'gallery_image_move_recover',
] as $module => $name) {
    $function =
        gallery_writer_functions(module_source($root . $module))[$name] ?? null;
    gallery_writer_check(
        is_array($function),
        'Missing journal boundary: ' . $name,
    );
    $body = gallery_writer_compact($function['body']);
    $begin = strpos($body, '$writerLock=gallery_edit_writer_begin();');
    $pair = strpos($body, 'gallery_image_move_model_lock(');
    gallery_writer_check(
        $begin !== false && $pair !== false && $begin < $pair,
        'Pair lock precedes global ownership: ' . $name,
    );
    gallery_writer_check(
        str_contains($body, '$locks=[];try{$locks=')
            && str_ends_with(
                $body,
                'finally{gallery_edit_writer_end($writerLock);}}}',
            ),
        'Journal boundary can leak global ownership: ' . $name,
    );
}

foreach ([
    'scan_gallery_images_owned',
    'scan_gallery_selected_images_owned',
    'scan_gallery_selected_uploaded_images_owned',
    'browser_upload_store_prepared_zip_batch_owned',
] as $name) {
    gallery_writer_check(
        php_source_contains(
            $allFunctions[$name]['body'],
            'find_gallery($galleryId, true)',
        ),
        'Cached pre-lock gallery read: ' . $name,
    );
}
gallery_writer_check(
    php_source_contains(
        $allFunctions['mobile_webdav_store_put_owned']['body'],
        "find_gallery((int) \$token['gallery_id'], true)",
    ),
    'WebDAV reused a pre-lock row.',
);
gallery_writer_check(
    php_source_contains(
        $allFunctions['gallery_trash_reconcile_entry_owned']['body'],
        '$currentEntry = gallery_trash_entry(',
    ),
    'Trash recovery trusted a stale lifecycle row.',
);
gallery_writer_check(
    php_source_contains(
        $allFunctions['save_gallery_thumbnail_bounds_owned']['body'],
        "find_gallery((int) (\$gallery['id'] ?? 0), true)",
    ),
    'Recursive bounds trusted an old folder path.',
);
gallery_writer_check(
    php_source_contains(
        $allFunctions['gallery_editor_set_cover_image_owned']['body'],
        'find_image($coverImageId, true)',
    )
        && !php_source_contains(
            $allFunctions['gallery_editor_set_cover_image_owned']['body'],
            '?: $fallbackGallery',
        ),
    'Cover persistence trusted stale ownership or a caller snapshot.',
);
gallery_writer_check(
    php_source_contains(
        $allFunctions['gallery_migration_sync_received_assets_owned']['body'],
        'gallery_migration_load_job(',
    ),
    'Migration recovery trusted caller job progress.',
);
gallery_writer_check(
    php_source_contains(
        $allFunctions['picture_manager_owned_images_for_selection']['body'],
        'find_image((int) $imageId, true)',
    ),
    'Copy validation reused a pre-lock image row.',
);
gallery_writer_check(
    php_source_contains(
        $allFunctions['gallery_migration_install_thumbnail']['body'],
        'find_image($imageId, true)',
    ),
    'Migration thumbnail installation reused a pre-lock image row.',
);
gallery_writer_check(
    str_starts_with(
        php_source_contract_tokens(
            '<?php ' . $allFunctions['media_renamer_execute_plan_owned']['body'],
        ),
        php_source_contract_tokens(
            '<?php {$plan = media_renamer_refresh_execution_plan($plan);',
        ),
    ),
    'Rename execution used a caller plan before revalidation.',
);

echo
    'PASS gallery writer guards: '
        . $checked
        . ' wrappers, lease and linked reservation refusal, journal lock ordering'
        . " and fresh-row reads\n";

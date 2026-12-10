<?php

declare(strict_types=1);

use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Actions\RestoreStaff;
use App\Modules\People\Actions\SaveStaff;

/**
 * Every file under app/ whose code (not its comments) names one of $classes, relative to backend/, sorted.
 *
 * @param  list<class-string>  $classes
 * @return list<string>
 */
function staffActionCallers(array $classes): array
{
    $names = array_map(fn (string $class): string => class_basename($class), $classes);
    $files = [];

    /** @var SplFileInfo $file */
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
            if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && in_array(class_basename($token[1]), $names, true)) {
                $files[] = substr($file->getPathname(), strlen(base_path()) + 1);
                break;
            }
        }
    }
    sort($files);

    return $files;
}

it('knows every caller of SaveStaff, ArchiveStaff and RestoreStaff, so R13 (no access bound: R11 skipped) stays safe', function (): void {
    // R13: with no access bound, WithinOwnRoles is skipped. The two web paths always bind one; CreateFirstAdmin is the
    // owner's, for a school with no staff yet. A new caller must be judged: a web path binds the request's access (an
    // access bound for anyone else is refused), anything else is added here with its reason.
    expect(staffActionCallers([SaveStaff::class, ArchiveStaff::class, RestoreStaff::class]))->toBe([
        'app/Modules/People/Actions/ArchiveStaff.php',
        'app/Modules/People/Actions/RestoreStaff.php',
        'app/Modules/People/Actions/SaveStaff.php',
        'app/Modules/People/Livewire/Staff/Form.php',
        'app/Modules/People/Livewire/Staff/Index.php',
        'app/Modules/People/Owner/CreateFirstAdmin.php',
    ]);
});

it('finds a caller that names the Action in code, and not one that names it only in a comment', function (): void {
    expect(staffActionCallers([SaveStaff::class]))->toContain('app/Modules/People/Owner/CreateFirstAdmin.php')
        // IdentityBinder mentions SaveStaff in a comment only.
        ->and(staffActionCallers([SaveStaff::class]))->not->toContain('app/Platform/Identity/IdentityBinder.php');
});

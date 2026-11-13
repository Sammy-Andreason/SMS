<?php

declare(strict_types=1);

namespace App\Modules\School\Models;

use App\Modules\School\Database\Factories\ClassSubjectFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A subject taught in a class. Written by SyncClassSubjects.
 *
 * @property string $id
 * @property string $school_id
 * @property string $class_id
 * @property string $subject_id
 */
#[Fillable(['class_id', 'subject_id'])]
#[Classified(DataClass::Config)]
#[UseFactory(ClassSubjectFactory::class)]
class ClassSubject extends Model
{
    /** @use HasFactory<ClassSubjectFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'class_subjects';
}

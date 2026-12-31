<?php

namespace App\Models\Hr;

use App\Foundation\Model;
use App\Models\User;
use App\Traits\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    use BelongsToCompany;

    protected $table = 'hr_employees';

    protected $fillable = ['code', 'name', 'email', 'phone', 'department_id', 'designation_id', 'shift_id', 'manager_id', 'joined_on'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class);
    }

    /**
     * The HR person in charge of this employee.
     */
    public function hr(): BelongsTo
    {
        return $this->belongsTo(self::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function leaves(): HasMany
    {
        return $this->hasMany(Leave::class);
    }

    public function isEmployedOn(string $date): bool
    {
        return $date >= $this->joined_on && (! $this->left_on || $date <= $this->left_on);
    }
}

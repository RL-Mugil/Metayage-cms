<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A non-working day of a patent office, used by deadline rules that shift a date to the next or previous business day. */
class OfficeHoliday extends Model
{
    protected $fillable = ['office', 'holiday_date', 'name', 'created_by'];

    protected $casts = ['holiday_date' => 'date'];
}

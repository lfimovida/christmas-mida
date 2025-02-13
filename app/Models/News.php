<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class News extends Model
{
    use HasFactory;
    protected $table = 'news';
    protected $guarded = [];

    protected $appends = ['time_elapsed'];

    public function getTimeElapsedAttribute()
    {
        $date = $this->created_at; // Use the column storing the date
        $givenDate = Carbon::parse($date);
        $currentDate = Carbon::now();

        $diffInMinutes = round($givenDate->diffInMinutes($currentDate));
        $diffInHours = round($givenDate->diffInHours($currentDate));
        $diffInDays = round($givenDate->diffInDays($currentDate));
        $diffInYears = round($givenDate->diffInYears($currentDate));

        if ($diffInYears > 0) {
            return $diffInYears . ' anos' . ($diffInYears > 1 ? 's' : '') . ' atrás';
        } elseif ($diffInDays > 0) {
            return $diffInDays . ' dia' . ($diffInDays > 1 ? 's' : '') . ' atrás';
        } elseif ($diffInHours > 0) {
            return $diffInHours . ' hora' . ($diffInHours > 1 ? 's' : '') . ' atrás';
        } elseif ($diffInMinutes > 0) {
            return $diffInMinutes . ' minuto' . ($diffInMinutes > 1 ? 's' : '') . ' atrás';
        } else {
            return 'just now';
        }
    }
}

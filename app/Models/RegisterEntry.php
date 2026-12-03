<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class RegisterEntry extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];
}

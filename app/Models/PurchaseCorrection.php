<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class PurchaseCorrection extends Model
{
    protected $guarded = [];
    protected function casts(): array { return ['calculation_snapshot' => 'array']; }
}

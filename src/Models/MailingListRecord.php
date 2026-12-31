<?php

namespace Goldnead\Marketing\Models;

use Goldnead\BrandContext\Concerns\HasBrand;
use Illuminate\Database\Eloquent\Model;

/**
 * @property bool $separate The list is kept for somebody else, see
 *                          `Data\MailingList::$separate`.
 * @property string|null $from_name Whose name its mails carry. NULL is the
 *                                  sender of the brand.
 */
class MailingListRecord extends Model
{
    use HasBrand;

    protected $table = 'marketing_lists';

    protected $guarded = [];

    protected $casts = [
        'double_opt_in' => 'boolean',
        'separate' => 'boolean',
    ];
}

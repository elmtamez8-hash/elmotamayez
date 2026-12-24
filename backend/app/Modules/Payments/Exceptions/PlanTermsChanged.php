<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use DomainException;

/** The teacher edited the plan between the officer reading it and pricing it. */
class PlanTermsChanged extends DomainException
{
    public function __construct()
    {
        parent::__construct('عدّل المدرّس هذه الباقة بعد أن فتحتها، فلم يُحفظ السعر. راجع تفاصيلها الجديدة ثم سعّرها.');
    }
}

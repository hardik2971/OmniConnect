<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;

/** Base for business-owned tables (have a business_id column). */
abstract class TenantModel extends BaseModel
{
    use BelongsToBusiness;
}

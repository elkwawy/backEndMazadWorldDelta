<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;

/**
 * Low fixes (L1) - DO NOT "modernise" this class.
 *
 * This controller deliberately extends the OLD
 * Illuminate\Routing\Controller (with AuthorizesRequests,
 * DispatchesJobs and ValidatesRequests). It still exists in
 * Laravel 12 and the code works - but every controller in the
 * project (~20 of them) calls $this->middleware(...) in its
 * constructor, and that method ONLY exists because of this
 * base class. If this class is ever changed to the empty
 * Laravel 12 form (no BaseController), EVERY constructor
 * middleware call fatals (Call to undefined method
 * Controller::middleware()) and every admin gate breaks at
 * once. The safe migration is to move all constructor
 * middleware to the HasMiddleware interface (static
 * middleware() method) on every controller FIRST, and only
 * then change this class. Until that migration is done, this
 * file must stay exactly as it is.
 */
class Controller extends BaseController
{
    use AuthorizesRequests, DispatchesJobs, ValidatesRequests;
}

<?php

namespace App\Support\CompanyMove;

/** Spec 372: `company:move --stop` was given; the run ends cleanly after its last committed batch. */
class StopRequested extends \RuntimeException
{
}

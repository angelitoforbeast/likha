<?php

namespace App\Support\OrgChart;

use RuntimeException;

/** Spec 379: the box named by a change is not in the chart. */
final class BoxMissing extends RuntimeException {}

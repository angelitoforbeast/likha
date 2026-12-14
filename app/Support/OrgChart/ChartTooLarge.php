<?php

namespace App\Support\OrgChart;

/** Spec 379: a chart change whose stored value would pass OrgChart::MAX_BYTES (422 chart_too_large). */
final class ChartTooLarge extends \RuntimeException {}

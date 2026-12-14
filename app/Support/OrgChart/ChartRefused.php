<?php

namespace App\Support\OrgChart;

use RuntimeException;

/** Spec 379: a chart change that breaks a rule. The message is the sentence people see (the bot's ChartRefused texts). */
final class ChartRefused extends RuntimeException {}

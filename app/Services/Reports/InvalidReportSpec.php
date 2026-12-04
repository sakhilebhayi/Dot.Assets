<?php

namespace App\Services\Reports;

use InvalidArgumentException;

/** A request named something the report does not offer. The message is for the person; nothing from the request is echoed back unescaped. */
class InvalidReportSpec extends InvalidArgumentException {}

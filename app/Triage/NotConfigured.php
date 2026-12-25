<?php

namespace App\Triage;

use RuntimeException;

/** A setting is missing, so trying again does not help. */
final class NotConfigured extends RuntimeException {}

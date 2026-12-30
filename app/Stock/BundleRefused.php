<?php

declare(strict_types=1);

namespace App\Stock;

use RuntimeException;

/** A bundle SaveBundle does not store. The message is Indonesian, names the SKU and is shown to staff. */
final class BundleRefused extends RuntimeException {}

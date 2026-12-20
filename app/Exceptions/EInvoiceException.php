<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Settings or invoice data cannot produce a valid EN16931 e-invoice.
 * The message is meant for the admin and names the setting to fix.
 */
class EInvoiceException extends RuntimeException {}

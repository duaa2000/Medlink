<?php

namespace App\Exceptions\Deletion;

use RuntimeException;

/**
 * A deletion the system refuses to perform. The message is written for the
 * admin who sees it in a notification, so it states what was refused and why in
 * plain words — never an id list, a query or any internal detail.
 */
class DeletionRefusedException extends RuntimeException {}

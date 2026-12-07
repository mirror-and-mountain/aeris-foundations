<?php

namespace MM\Aeris\Workers\Exceptions;

use RuntimeException;

/** An operator-safe failure containing no raw subprocess output or credentials. */
class WorkerBundleFailure extends RuntimeException {}

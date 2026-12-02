<?php

namespace MM\Aeris\Exceptions;

use RuntimeException;

/** An explicit HTTP rejection without any claimed worker update acceptance. */
class WorkerUpdateRejected extends RuntimeException {}

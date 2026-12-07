<?php

namespace MM\Aeris\Workers\Exceptions;

use RuntimeException;

/** An explicit HTTP rejection without any claimed worker update acceptance. */
class WorkerUpdateRejected extends RuntimeException {}

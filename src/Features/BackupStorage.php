<?php

namespace MM\Aeris\Features;

use Closure;

final readonly class BackupStorage
{
    /**
     * Advertise backup locations that operators can select for sites and as the portal default.
     *
     * @param  string  $id  Unique provider identifier.
     * @param  string  $title  Display name.
     * @param  Closure  $locations  Return currently selectable location handles mapped to display labels, without network calls.
     * @param  Closure  $owns  Return whether a recorded location handle belongs to this provider.
     * @param  Closure  $label  Return a display label for an owned handle, including unavailable ones.
     * @param  Closure  $disk  Build a stream-capable filesystem for an owned handle.
     * @param  Closure|null  $prepare  Optional check run before writing a backup to an owned handle.
     * @return void
     */
    public function __construct(
        public string $id,
        public string $title,
        public Closure $locations,
        public Closure $owns,
        public Closure $label,
        public Closure $disk,
        public ?Closure $prepare = null,
    ) {}
}

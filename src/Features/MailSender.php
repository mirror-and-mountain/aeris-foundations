<?php

namespace MM\Aeris\Features;

use Closure;

final readonly class MailSender
{
    /**
     * Advertise a transport that operators can select for operator or customer mail.
     *
     * @param  string  $id  Unique sender identifier stored in mail settings.
     * @param  string  $title  Display name in the Mail settings selects.
     * @param  Closure  $available  Cheap boolean check, without network calls, for whether the sender is offered.
     * @param  Closure  $transport  Build the Symfony transport, throwing a TransportExceptionInterface when unusable.
     * @param  Closure|null  $verify  Optional live check run when the sender is selected, throwing a TransportExceptionInterface on failure.
     * @return void
     */
    public function __construct(
        public string $id,
        public string $title,
        public Closure $available,
        public Closure $transport,
        public ?Closure $verify = null,
    ) {}
}

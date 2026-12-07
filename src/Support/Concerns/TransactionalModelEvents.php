<?php

namespace MM\Aeris\Support\Concerns;

trait TransactionalModelEvents
{
    /**
     * Commit model changes and their event outbox records together.
     *
     * @param  array<string, mixed>  $options  Eloquent save options.
     * @return bool
     */
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn () => parent::save($options));
    }

    /**
     * Preserve deletion event snapshots in the same transaction as the deletion.
     *
     * @return bool|null
     */
    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(fn () => parent::delete());
    }
}

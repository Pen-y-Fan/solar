<?php

declare(strict_types=1);

namespace App\Domain\Energy\Actions;

use App\Support\Actions\ActionResult;
use App\Support\Actions\Contracts\ActionInterface;

class AgileImport implements ActionInterface
{
    /**
     * @deprecated Use execute() returning ActionResult instead.
     */
    public function run(): void
    {
        $this->execute();
    }

    /**
     * @throws \Throwable
     */
    public function execute(): ActionResult
    {
        return app(RefreshOctopusTariffs::class)->refresh(import: true, export: false);
    }
}

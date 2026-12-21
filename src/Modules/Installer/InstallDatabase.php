<?php

declare(strict_types=1);

namespace Tangent\Modules\Installer;

/** @phpstan-import-type InstallInput from InstallerInput */
interface InstallDatabase
{
    /** Run migrations and create or recover the first workspace admin. */
    /** @param InstallInput $input */
    public function initialize(array $input): int;
}

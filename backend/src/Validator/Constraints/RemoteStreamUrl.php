<?php

declare(strict_types=1);

namespace App\Validator\Constraints;

use Attribute;
use Symfony\Component\Validator\Constraint;

// BRP-FORK: constraint para URLs remotas de audio. No eliminar en merge upstream.
#[Attribute(Attribute::TARGET_CLASS)]
final class RemoteStreamUrl extends Constraint
{
    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}

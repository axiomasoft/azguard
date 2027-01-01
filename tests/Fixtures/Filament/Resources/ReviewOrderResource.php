<?php

declare(strict_types=1);

namespace AzGuard\Tests\Fixtures\Filament\Resources;

use AzGuard\Filament\Contracts\DeclaresResourceAbilities;
use AzGuard\Filament\ResourceAbilities;

final class ReviewOrderResource extends OrderResource implements DeclaresResourceAbilities
{
    protected static ?string $slug = 'reviews';

    public static function azGuardAbilities(): ResourceAbilities
    {
        return new ResourceAbilities('review_order', 'view_any', 'review_order');
    }
}

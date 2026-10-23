<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Tests\Fixtures\Resources;

use AmjadIqbal\FilamentCrmSync\Actions\OpenInCrmAction;
use AmjadIqbal\FilamentCrmSync\Actions\SyncToCrmAction;
use AmjadIqbal\FilamentCrmSync\Actions\SyncToCrmBulkAction;
use AmjadIqbal\FilamentCrmSync\Tables\CrmSyncStatusColumn;
use AmjadIqbal\FilamentCrmSync\Tests\Fixtures\Lead;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class LeadResource extends Resource
{
    protected static ?string $model = Lead::class;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('first_name'),
                TextColumn::make('email'),
                CrmSyncStatusColumn::make(),
            ])
            ->recordActions([
                SyncToCrmAction::make(),
                OpenInCrmAction::make(),
            ])
            ->toolbarActions([
                SyncToCrmBulkAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => LeadResource\ListLeads::route('/'),
            'view' => LeadResource\ViewLead::route('/{record}'),
        ];
    }
}

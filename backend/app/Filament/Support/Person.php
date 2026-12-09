<?php

namespace App\Filament\Support;

use App\Support\Roles;
use Filament\Tables\Columns\TextColumn;

/**
 * SOW 2.16 "figures only with no sensitive items": who a player is (email, name) shows only to someone with the
 * players area. Everyone else sees "Player N", so orders, memberships and the rest still add up without naming anyone.
 */
final class Person
{
    public static function canSee(): bool
    {
        return Roles::allows('players');
    }

    public static function anonymous(int|string|null $id): string
    {
        return $id ? 'Player '.$id : 'A player';
    }

    /**
     * A table column with the player's email (searchable) for those with the players area, or "Player N" otherwise.
     * $user is the relation path to the player, e.g. "user" or "order.user".
     */
    public static function column(string $user = 'user', string $label = 'Player', bool $names = false): TextColumn
    {
        $see = self::canSee();
        $col = TextColumn::make($user.'.email')->label($label)
            ->formatStateUsing(fn ($state, $record) => $see ? $state : self::anonymous(data_get($record, $user.'.id')));
        if ($see) {
            $col->searchable();
            if ($names) {
                $col->description(fn ($record) => trim(data_get($record, $user.'.first_name').' '.data_get($record, $user.'.last_name')));
            }
        }

        return $col;
    }
}

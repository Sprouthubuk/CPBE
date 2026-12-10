<?php

namespace App\Filament\Resources\Users;

use App\Exceptions\RefusedException;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Support\Money;
use App\Models\AdminAction;
use App\Models\LoyaltyProgramme;
use App\Models\User;
use App\Services\Loyalty;
use App\Services\Settings;
use App\Services\Wallet;
use App\Support\PersonalData;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Players. Accounts are never deleted; money and holds change only through the actions here, each with a reason. */
class UserResource extends Resource
{
    /** Admin roles (App\Support\Roles): the players area. */
    public static function canAccess(): bool
    {
        return Roles::allows('players');
    }

    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?string $navigationLabel = 'Players';

    protected static ?string $modelLabel = 'player';

    protected static ?int $navigationSort = 3;

    protected static string|\UnitEnum|null $navigationGroup = 'Players & Money';

    public const MAX_ADJUST_PENCE = 50000;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Details')->columns(2)->components([
                TextInput::make('first_name')->required()->maxLength(60),
                TextInput::make('last_name')->required()->maxLength(60),
                TextInput::make('email')->disabled(),
                DatePicker::make('date_of_birth')->required()->before(now()->subYears(18)),
                TextInput::make('phone')->maxLength(30),
                TextInput::make('address_line1')->maxLength(120),
                TextInput::make('address_line2')->maxLength(120),
                TextInput::make('city')->maxLength(80),
                TextInput::make('postcode')->maxLength(12),
                Toggle::make('name_hidden')->label('Show as "Anonymous" on the site')
                    ->helperText('For a player who asked not to be named: winners, winning numbers and entry lists show "Anonymous" (Terms 8.2).'),
            ]),
            // Every change to a player's details is logged with a reason (the log names the fields, not the details).
            Section::make('Reason For The Change')->visibleOn('edit')->components([
                TextInput::make('change_reason')->label('Why are you changing these details?')->required()->maxLength(300)->dehydrated(false),
            ]),
            // Read only: only the player changes their choices (or self-exclusion clears them).
            Section::make('Marketing Consent')->columns(2)->components([
                TextEntry::make('marketing_email_shown')->label('Email')->state(fn (?User $record) => self::consent($record?->marketing_email, $record?->marketing_email_consent_at)),
                TextEntry::make('marketing_sms_shown')->label('SMS')->state(fn (?User $record) => self::consent($record?->marketing_sms, $record?->marketing_sms_consent_at)),
            ]),
        ]);
    }

    private static function consent(?bool $on, ?\DateTimeInterface $at): string
    {
        return match (true) {
            ! $on => 'Not agreed',
            $at === null => 'Agreed, date not known',
            default => 'Agreed '.Carbon::instance($at)->timezone('Europe/London')->format('j M Y, H:i'),
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('first_name')->label('Name')->formatStateUsing(fn ($state, User $u) => $u->first_name.' '.$u->last_name)->searchable(['first_name', 'last_name']),
                TextColumn::make('email')->searchable()->copyable(),
                TextColumn::make('wallet')->state(fn (User $u) => Money::show(app(Wallet::class)->total($u))),
                IconColumn::make('email_verified_at')->label('Email')->boolean()->state(fn (User $u) => $u->email_verified_at !== null),
                IconColumn::make('id_verified_at')->label('ID')->boolean()->state(fn (User $u) => $u->id_verified_at !== null),
                TextColumn::make('flags')->badge()->separator(',')->state(fn (User $u) => array_values(array_filter([
                    $u->is_admin ? 'admin' : null, $u->is_staff ? 'staff' : null, $u->on_hold_at ? 'on hold' : null, $u->closed_at ? 'closed' : null,
                    $u->self_excluded_until?->isFuture() ? 'self-excluded' : null, $u->cool_off_until?->isFuture() ? 'break' : null,
                ]))),
                TextColumn::make('created_at')->label('Joined')->date('j M Y', 'Europe/London')->sortable(),
            ])
            ->filters([
                TernaryFilter::make('on_hold_at')->label('On hold')->nullable(),
                TernaryFilter::make('is_staff')->label('Staff'),
            ])
            ->recordActions([
                EditAction::make(),
                ActionGroup::make([
                    self::reasoned('hold', 'Put on hold', fn (User $u) => ! $u->on_hold_at, function (User $u, string $reason) {
                        // on_hold_reason holds 200 characters; the full reason is in the admin log.
                        $u->forceFill(['on_hold_at' => now(), 'on_hold_reason' => mb_substr($reason, 0, 200)])->save();
                    }),
                    self::reasoned('release', 'Release hold', fn (User $u) => (bool) $u->on_hold_at, function (User $u) {
                        $u->forceFill(['on_hold_at' => null, 'on_hold_reason' => null])->save();
                    }),
                    self::reasoned('id_verified', 'Mark ID checked', fn (User $u) => ! $u->id_verified_at, function (User $u) {
                        $u->forceFill(['id_verified_at' => now()])->save();
                    }),
                    self::reasoned('staff', 'Mark as staff (can’t play)', fn (User $u) => ! $u->is_staff, function (User $u) {
                        $u->forceFill(['is_staff' => true])->save();
                    }),
                    Action::make('exportData')->label('Export personal data')->icon(Heroicon::OutlinedArrowDownTray)
                        ->modalDescription('Everything we hold about this player, for a subject access request (one month to reply). Downloaded as a file to send them securely; logged.')
                        ->schema([Textarea::make('reason')->label('Why (e.g. "Subject access request emailed 1 Dec")')->required()->maxLength(300)])
                        ->action(function (User $u, array $data) {
                            AdminAction::record(auth()->user(), 'player.data_exported', (string) $u->id, $data['reason']);

                            return response()->streamDownload(
                                fn () => print (json_encode(PersonalData::export($u), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
                                'personal-data-'.$u->id.'-'.now()->format('Y-m-d').'.json', ['Content-Type' => 'application/json']);
                        }),
                    Action::make('points')->label('Adjust loyalty points')->icon(Heroicon::OutlinedStar)
                        ->visible(fn (User $u) => ! $u->is_admin && LoyaltyProgramme::query()->exists() && Roles::allows('marketing'))
                        ->schema([
                            Select::make('programme')->options(fn () => LoyaltyProgramme::query()->pluck('name', 'id')->all())->required(),
                            TextInput::make('points')->integer()->required()->helperText('Negative to take points off.')->rule('not_in:0'),
                            Textarea::make('reason')->required()->maxLength(300),
                        ])
                        ->action(function (User $u, array $data) {
                            app(Loyalty::class)->adjust(auth()->user(), $u, LoyaltyProgramme::query()->findOrFail($data['programme']), (int) $data['points'], $data['reason']);
                            Notification::make()->success()->title('Points adjusted')->send();
                        }),
                    Action::make('role')->label('Admin access')->icon(Heroicon::OutlinedKey)
                        ->visible(fn (User $u) => $u->id !== auth()->id() && Roles::allows('team'))
                        ->schema([
                            Select::make('role')->label('Role')->options(['none' => 'No admin access (player)'] + Roles::ROLES)
                                ->default(fn (User $u) => Roles::of($u) ?? 'none')->required()->live(),
                            // SOW 2.16: what this person can see and do, ticked area by area; or the role's usual set.
                            Toggle::make('custom')->label('Choose exactly what they can see and do')->live()
                                ->default(fn (User $u) => is_array($u->admin_permissions))
                                ->visible(fn (Get $get) => ! in_array($get('role'), ['none', 'admin'], true)),
                            CheckboxList::make('areas')->label('They can open')->options(Roles::AREA_LABELS)->columns(2)
                                ->default(fn (User $u) => $u->admin_permissions ?? Roles::defaultsFor(Roles::of($u) ?? 'support'))
                                ->helperText('Figures only: leave out "Players and who they are", Marketing and the areas marked personal by nature. Reports, orders, memberships and the rest then show "Player N", never a name or email, and customer lists can\'t be exported.')
                                ->visible(fn (Get $get) => $get('custom') && ! in_array($get('role'), ['none', 'admin'], true)),
                            Textarea::make('reason')->required()->maxLength(300),
                        ])
                        ->action(function (User $u, array $data) {
                            $role = $data['role'] === 'none' ? null : $data['role'];
                            $areas = $role !== null && $role !== 'admin' && ! empty($data['custom'])
                                ? array_values(array_intersect(array_keys(Roles::AREAS), (array) ($data['areas'] ?? []))) : null;
                            // Anyone with a role can't play (PlayCheck), and keeps "can't play" if the role is taken away.
                            $u->forceFill(['is_admin' => $role !== null, 'admin_role' => $role, 'admin_permissions' => $areas,
                                'is_staff' => $role !== null ? true : $u->is_staff])->save();
                            AdminAction::record(auth()->user(), 'player.role', (string) $u->id, $data['reason'], ['role' => $role, 'areas' => $areas]);
                            Notification::make()->success()->title('Access saved')->send();
                        }),
                    self::reasoned('verify_email', 'Confirm email by hand', fn (User $u) => ! $u->email_verified_at, function (User $u) {
                        $u->markEmailAsVerified();
                    }),
                    Action::make('credit')->label('Add wallet credit')->icon(Heroicon::OutlinedBanknotes)
                        ->visible(fn (User $u) => $u->id !== auth()->id() && ! $u->is_admin && ! $u->is_staff)
                        ->schema([
                            Select::make('bucket')->options(['bonus' => 'Bonus (expires)', 'deposit' => 'Deposit', 'winnings' => 'Winnings (withdrawable)'])->default('bonus')->required(),
                            Money::input('amount', 'Amount')->required(),
                            Textarea::make('reason')->required()->maxLength(300),
                            TextInput::make('confirm')->label('Type the amount again to confirm, e.g. ADD 5.00')->required(),
                        ])
                        ->action(function (User $u, array $data) {
                            $pence = (int) $data['amount'];
                            if ($pence < 1 || $pence > self::MAX_ADJUST_PENCE || trim(strtoupper($data['confirm'])) !== 'ADD '.number_format($pence / 100, 2, '.', '')) {
                                Notification::make()->danger()->title('Not added')->body('Between £0.01 and '.Money::show(self::MAX_ADJUST_PENCE).', confirmed exactly.')->send();

                                return;
                            }
                            $ref = 'admin:'.Str::uuid();
                            app(Wallet::class)->credit($u, $data['bucket'], $pence, 'Added by us · '.mb_substr($data['reason'], 0, 80), $ref, null,
                                $data['bucket'] === 'bonus' ? now()->addDays(Settings::bonusExpiryDays()) : null);
                            AdminAction::record(auth()->user(), 'wallet.credit', (string) $u->id, $data['reason'], ['bucket' => $data['bucket'], 'pence' => $pence, 'ref' => $ref]);
                            Notification::make()->success()->title(Money::show($pence).' added')->send();
                        }),
                    Action::make('debit')->label('Remove wallet credit')->icon(Heroicon::OutlinedMinusCircle)->color('danger')
                        ->visible(fn (User $u) => $u->id !== auth()->id() && ! $u->is_admin && ! $u->is_staff)
                        ->schema([
                            Select::make('bucket')->options(['bonus' => 'Bonus', 'deposit' => 'Deposit', 'winnings' => 'Winnings'])->default('bonus')->required(),
                            Money::input('amount', 'Amount')->required(),
                            Textarea::make('reason')->required()->maxLength(300),
                            TextInput::make('confirm')->label('Type the amount again to confirm, e.g. REMOVE 5.00')->required(),
                        ])
                        ->action(function (User $u, array $data) {
                            $pence = (int) $data['amount'];
                            if ($pence < 1 || trim(strtoupper($data['confirm'])) !== 'REMOVE '.number_format($pence / 100, 2, '.', '')) {
                                Notification::make()->danger()->title('Not removed')->body('Confirm the exact amount.')->send();

                                return;
                            }
                            $ref = 'admin-debit:'.Str::uuid();
                            try {
                                app(Wallet::class)->adminDebit($u->id, $data['bucket'], $pence, 'Removed by us · '.mb_substr($data['reason'], 0, 80), $ref);
                            } catch (RefusedException $e) {
                                Notification::make()->danger()->title('Not removed')->body($e->getMessage())->send();

                                return;
                            }
                            AdminAction::record(auth()->user(), 'wallet.debit', (string) $u->id, $data['reason'], ['bucket' => $data['bucket'], 'pence' => $pence, 'ref' => $ref]);
                            Notification::make()->success()->title(Money::show($pence).' removed')->send();
                        }),
                ]),
            ]);
    }

    private static function reasoned(string $name, string $label, \Closure $visible, \Closure $do): Action
    {
        return Action::make($name)->label($label)->visible($visible)->requiresConfirmation()
            ->schema([Textarea::make('reason')->required()->maxLength(300)])
            ->action(function (User $record, array $data) use ($name, $do) {
                $do($record, $data['reason']);
                AdminAction::record(auth()->user(), 'player.'.$name, (string) $record->id, $data['reason']);
                Notification::make()->success()->title('Done')->send();
            });
    }

    public static function getPages(): array
    {
        return ['index' => ListUsers::route('/'), 'edit' => EditUser::route('/{record}/edit')];
    }
}

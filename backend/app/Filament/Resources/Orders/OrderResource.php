<?php

namespace App\Filament\Resources\Orders;

use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Support\Money;
use App\Filament\Support\Person;
use App\Models\AdminAction;
use App\Models\Dispute;
use App\Models\Order;
use App\Services\Disputes;
use App\Services\Orders;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Orders are read-only here: money moves only through the order services. */
class OrderResource extends Resource
{
    /** Admin roles (App\Support\Roles): the orders area. */
    public static function canAccess(): bool
    {
        return Roles::allows('orders');
    }

    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?int $navigationSort = 2;

    protected static string|\UnitEnum|null $navigationGroup = 'Players & Money';

    public static function getNavigationBadge(): ?string
    {
        $n = Order::query()->where('needs_attention', true)->count();

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('number')->searchable()->copyable(),
                Person::column(), // SOW 2.16: "Player N" without the players area
                TextColumn::make('order_type')->label('Type')->badge(),
                TextColumn::make('status')->badge()->color(fn (string $state) => ['paid' => 'success', 'pending_payment' => 'warning', 'created' => 'warning', 'refunded' => 'info'][$state] ?? 'gray'),
                TextColumn::make('total_pence')->label('Total')->formatStateUsing(fn ($state) => Money::show($state)),
                TextColumn::make('card_pence')->label('Card')->formatStateUsing(fn ($state) => Money::show($state)),
                TextColumn::make('wallet_pence')->label('Wallet')->formatStateUsing(fn ($state) => Money::show($state)),
                TextColumn::make('card_type')->placeholder('—'),
                IconColumn::make('needs_attention')->boolean()->label('Attention'),
                TextColumn::make('attention_reason')->wrap()->limit(80)->toggleable(),
                TextColumn::make('created_at')->dateTime('j M Y, H:i', 'Europe/London')->sortable(),
            ])
            ->filters([
                Filter::make('needs_attention')->label('Needs attention')->query(fn (Builder $q) => $q->where('needs_attention', true))->default(),
                SelectFilter::make('status')->options(array_combine($s = ['created', 'pending_payment', 'paid', 'failed', 'cancelled', 'expired', 'refunded'], $s)),
            ])
            ->recordActions([
                Action::make('check')->label('Check with Cashflows')->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (Order $o) => $o->gateway_ref && $o->status !== 'paid')
                    ->action(function (Order $o) {
                        $o = app(Orders::class)->syncWithGateway($o);
                        Notification::make()->title('Order is '.$o->status)->send();
                    }),
                // SOW 2.16: refunds recorded in the admin and processed through the payment provider.
                Action::make('refund')->label('Record a refund')->icon(Heroicon::OutlinedReceiptRefund)->color('warning')
                    ->visible(fn (Order $o) => $o->status === 'paid' && Roles::allows('finance'))
                    ->modalDescription(fn (Order $o) => ($o->card_pence > 0 ? 'Pay back '.Money::show($o->card_pence).' to the card in Cashflows yourself; this records it. ' : '')
                        .($o->isDeposit() ? 'The top-up comes back out of the wallet (what is left of it). '
                            : ($o->wallet_pence > 0 ? Money::show($o->wallet_pence).' goes back to the wallet balances it came from. ' : ''))
                        .($o->order_type === 'membership' ? 'The membership itself carries on: end it from Memberships if it should stop. '
                            : 'Referral and loyalty rewards from it are reversed, and its tickets come out of any draw still open (you’re told about any that can’t).'))
                    ->schema([Textarea::make('reason')->required()->maxLength(300)])
                    ->action(function (Order $o, array $data) {
                        app(Orders::class)->recordRefund($o, auth()->user(), $data['reason']);
                        Notification::make()->success()->title('Refund recorded for '.$o->number)->send();
                    }),
                Action::make('dispute')->label('Log a dispute')->icon(Heroicon::OutlinedShieldExclamation)->color('danger')
                    ->visible(fn (Order $o) => $o->status === 'paid' && $o->card_pence > 0 && Roles::allows('finance'))
                    ->schema([
                        Select::make('kind')->options(Dispute::KINDS)->default('chargeback')->required(),
                        TextInput::make('reference')->label('Provider case reference')->maxLength(80),
                        Money::input('amount_pence', 'Amount')->default(fn (Order $o) => $o->card_pence)->required(),
                        TextInput::make('reason')->label('Reason given')->required()->maxLength(200),
                        DatePicker::make('respond_by')->label('Respond by'),
                    ])
                    ->action(function (Order $o, array $data) {
                        app(Disputes::class)->log(auth()->user(), $o, $data);
                        Notification::make()->success()->title('Dispute logged')->body('Open Disputes for its evidence pack.')->send();
                    }),
                Action::make('evidence')->label('Evidence pack')->icon(Heroicon::OutlinedDocumentText)
                    ->visible(fn (Order $o) => $o->status !== 'created' && Roles::allows('finance'))
                    ->url(fn (Order $o) => route('admin.evidence', $o->number))->openUrlInNewTab(),
                Action::make('resolve')->label('Mark handled')->icon(Heroicon::OutlinedCheck)->color('success')
                    ->visible(fn (Order $o) => $o->needs_attention)
                    ->schema([Textarea::make('reason')->label('What was done')->required()->maxLength(300)])
                    ->action(function (Order $o, array $data) {
                        $o->forceFill(['needs_attention' => false])->save();
                        AdminAction::record(auth()->user(), 'order.attention_handled', $o->number, $data['reason'], ['was' => $o->attention_reason]);
                        Notification::make()->success()->title('Marked handled')->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListOrders::route('/')];
    }
}

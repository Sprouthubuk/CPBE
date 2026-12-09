<?php

namespace App\Filament\Resources\ContactMessages;

use App\Filament\Resources\ContactMessages\Pages\ListContactMessages;
use App\Models\ContactMessage;
use App\Services\Support;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * SOW 2.21: contacts and complaints from the website, each with a reference number, status, notes, the response and
 * the dates and times. Who did what is also in the admin log.
 */
class ContactMessageResource extends Resource
{
    /** Admin roles (App\Support\Roles): the messages area. */
    public static function canAccess(): bool
    {
        return Roles::allows('messages');
    }

    protected static ?string $model = ContactMessage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?string $navigationLabel = 'Support & Complaints';

    protected static ?string $modelLabel = 'message';

    protected static ?string $slug = 'contact-messages';

    protected static ?int $navigationSort = 6;

    protected static string|\UnitEnum|null $navigationGroup = 'Site';

    public static function getNavigationBadge(): ?string
    {
        $open = ContactMessage::query()->whereIn('status', ['new', 'in_progress'])->count();

        return $open ? (string) $open : null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    private static function when($at): string
    {
        return $at ? $at->timezone('Europe/London')->format('j M Y, H:i') : '—';
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(fn (ContactMessage $record) => ContactMessage::KINDS[$record->kind].' '.$record->reference)->columns(3)->components([
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => ContactMessage::STATUSES[$state] ?? $state),
                TextEntry::make('created_at')->label('Received')->formatStateUsing(fn ($state, ContactMessage $record) => self::when($record->created_at)),
                TextEntry::make('closed_at')->label('Closed')->formatStateUsing(fn ($state, ContactMessage $record) => self::when($record->closed_at))->placeholder('—'),
                TextEntry::make('name'), TextEntry::make('email')->copyable(), TextEntry::make('topic'),
                TextEntry::make('order_number')->label('Order')->placeholder('—'),
                TextEntry::make('user.email')->label('Player account')->placeholder('Not signed in'),
                TextEntry::make('message')->columnSpanFull(), // shown as text, never as HTML
            ]),
            Section::make('Response')->columns(2)->components([
                TextEntry::make('response')->columnSpanFull()->placeholder('No response yet'),
                TextEntry::make('responder.email')->label('By')->formatStateUsing(fn (ContactMessage $record) => $record->responder?->getFilamentName() ?: $record->responder?->email)->placeholder('—'),
                TextEntry::make('responded_at')->label('Sent')->formatStateUsing(fn ($state, ContactMessage $record) => self::when($record->responded_at))->placeholder('—'),
            ]),
            Section::make('Notes')->components([
                RepeatableEntry::make('notes')->hiddenLabel()->placeholder('No notes yet')->columns(3)->schema([
                    TextEntry::make('note')->columnSpan(2),
                    TextEntry::make('admin.email')->label('By')->formatStateUsing(fn ($state, $record) => ($record->admin?->getFilamentName() ?: $state).' · '.self::when($record->created_at)),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('reference')->searchable()->copyable()->weight('bold'),
                TextColumn::make('kind')->badge()->formatStateUsing(fn ($state) => ContactMessage::KINDS[$state] ?? $state)
                    ->color(fn ($state) => $state === 'complaint' ? 'danger' : 'gray'),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => ContactMessage::STATUSES[$state] ?? $state)
                    ->color(fn ($state) => match ($state) {
                        'new' => 'warning', 'in_progress' => 'info', 'resolved' => 'success', default => 'gray'
                    }),
                TextColumn::make('name')->searchable(), TextColumn::make('email')->searchable()->toggleable(),
                TextColumn::make('topic')->toggleable(), TextColumn::make('message')->limit(50)->toggleable(),
                TextColumn::make('created_at')->label('Received')->dateTime('j M Y, H:i', 'Europe/London')->sortable(),
                TextColumn::make('responded_at')->label('Responded')->dateTime('j M Y, H:i', 'Europe/London')->sortable()->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->options(ContactMessage::STATUSES)->multiple()->default(['new', 'in_progress']),
                SelectFilter::make('kind')->label('Type')->options(ContactMessage::KINDS),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('respond')->label('Reply')->icon(Heroicon::OutlinedPaperAirplane)
                    ->modalDescription(fn (ContactMessage $record) => 'Emailed to '.$record->email.' with reference '.$record->reference.'. Shown as plain text.')
                    ->schema([
                        Textarea::make('response')->required()->rows(8)->maxLength(5000)->default(fn (ContactMessage $record) => $record->response),
                        Toggle::make('resolve')->label('Mark it resolved')->default(true),
                    ])
                    ->action(function (ContactMessage $record, array $data) {
                        $sent = app(Support::class)->respond($record, $data['response'], auth()->user(), (bool) $data['resolve']);
                        $sent ? Notification::make()->success()->title('Reply sent')->send()
                            : Notification::make()->warning()->title('Reply saved, but the email couldn’t be sent. Try again or send it from your inbox.')->send();
                    }),
                Action::make('note')->label('Add note')->icon(Heroicon::OutlinedPencilSquare)
                    ->schema([Textarea::make('note')->required()->rows(4)->maxLength(2000)->helperText('Internal only: the customer never sees notes.')])
                    ->action(fn (ContactMessage $record, array $data) => app(Support::class)->addNote($record, $data['note'], auth()->user())),
                Action::make('status')->label('Status')->icon(Heroicon::OutlinedFlag)
                    ->schema([Select::make('status')->options(ContactMessage::STATUSES)->required()->default(fn (ContactMessage $record) => $record->status)])
                    ->action(fn (ContactMessage $record, array $data) => app(Support::class)->setStatus($record, $data['status'], auth()->user())),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListContactMessages::route('/')];
    }
}

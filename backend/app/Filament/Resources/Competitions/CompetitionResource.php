<?php

namespace App\Filament\Resources\Competitions;

use App\Filament\Resources\Competitions\Pages\CreateCompetition;
use App\Filament\Resources\Competitions\Pages\EditCompetition;
use App\Filament\Resources\Competitions\Pages\ListCompetitions;
use App\Filament\Support\Money;
use App\Http\Presenters\CompetitionPresenter;
use App\Models\BundleTier;
use App\Models\Competition;
use App\Models\CompetitionPriceRule;
use App\Models\MembershipTier;
use App\Models\Setting;
use App\Services\Bundles;
use App\Services\CompetitionState;
use App\Services\PromoCap;
use App\Services\Publishing;
use App\Support\GameIds;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class CompetitionResource extends Resource
{
    /** Admin roles (App\Support\Roles): the competitions area. */
    public static function canAccess(): bool
    {
        return Roles::allows('competitions');
    }

    protected static ?string $model = Competition::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTrophy;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?int $navigationSort = 1;

    protected static string|\UnitEnum|null $navigationGroup = 'Competitions';

    public const GAMES = [
        'classic' => 'Classic reveal', 'scratch_card' => 'Scratch Card', 'spin_wheel' => 'Spin the Wheel', 'bingo_card' => 'Bingo Card', 'balloon_pop' => 'Balloon Pop',
        'hook_a_duck' => 'Hook a Duck', 'claw_machine' => 'Claw Machine', 'coin_drop' => 'Coin Drop', 'slots' => 'Slots', 'gems' => 'Gems',
        'whack_a_mole' => 'Whack-a-Mole', 'pinata' => 'Piñata',
    ];

    public static function form(Schema $schema): Schema
    {
        $locked = fn (?Competition $record) => $record?->verity_ref !== null;

        return $schema->components([
            Section::make('Competition')->columns(2)->components([
                TextInput::make('title')->required()->maxLength(120)->live(onBlur: true)
                    ->afterStateUpdated(fn (Set $set, Get $get, ?string $state, ?Competition $record) => $record ? null : $set('slug', Str::slug((string) $state))),
                TextInput::make('slug')->required()->maxLength(120)->alphaDash()->unique(ignoreRecord: true)->helperText('The web address: /competitions/slug'),
                Select::make('type')->options(['instant' => 'Instant win', 'draw' => 'Draw'])->required()->live()->disabled($locked),
                Select::make('game')->label('Reveal game')->options(self::GAMES)->live()->visible(fn (Get $get) => $get('type') === 'instant')->required(fn (Get $get) => $get('type') === 'instant'),
                // Presentation only: the result is decided before the game appears, whatever the skin.
                Select::make('skin')->label('Game skin')->options(GameIds::skinLabels())->default('classic')->required()->live()
                    ->helperText(fn (Get $get) => ($get('skin') ?? 'classic') !== 'classic' && $get('type') === 'instant' && $get('game') && ! GameIds::skinCovers($get('skin'), $get('game'))
                        ? 'This skin has no version of '.(self::GAMES[$get('game')] ?? $get('game')).': the classic look will play.'
                        : 'Changes how the reveal game looks, never the result.'),
                FileUpload::make('image')->image()->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])->disk('public')->directory('competitions')->imageEditor()->maxSize(4096)->required(),
                TextInput::make('subtitle')->maxLength(120)->helperText('Under the price, e.g. "£50 cash alternative". Leave empty for instant wins to show the number of prizes.'),
                Toggle::make('featured')->helperText('Shown first on the home page.'),
                // SOW 2.2: display only; the cap itself is fixed once published.
                Toggle::make('show_sold_percent')->label('Show percentage sold')->default(true)
                    ->helperText('The progress bar and "% sold" on cards and the competition page.'),
                Toggle::make('show_ticket_limit')->label('Show ticket limit')->default(true)
                    ->helperText('"Max N" and "N of M left". Hiding either one also hides the tickets-left count.'),
                TagsInput::make('tags'),
                Textarea::make('description')->rows(4)->columnSpanFull(),
                Textarea::make('how_to_play')->rows(3)->columnSpanFull(),
                Select::make('members_only_tier_ids')->label('Members only (optional)')->multiple()->columnSpanFull()
                    ->options(fn () => MembershipTier::query()->orderBy('sort')->pluck('name', 'id')->all())
                    ->dehydrateStateUsing(fn ($state) => $state ? array_map('intval', $state) : null)
                    ->helperText('Amendment 4: only members of these tiers can buy tickets. The free postal route stays open to everyone, as the law requires.'),
                TextInput::make('watch_info')->label('How to watch the draw (optional)')->maxLength(200)->placeholder(fn () => Setting::get('draw_watch_default'))->columnSpanFull(),
                TextInput::make('stream_url')->label('Live stream link (optional)')->url()->startsWith(['https://'])->maxLength(300)
                    ->placeholder(fn () => Setting::get('draw_stream_default') ?: 'https://www.facebook.com/…/live')->columnSpanFull()
                    ->helperText('Shown as a "Watch Live" button on the competition page. Empty uses the default in Settings.'),
                TextInput::make('stream_embed_url')->label('Live stream player for the website (optional)')->url()->startsWith(['https://'])->maxLength(300)
                    ->placeholder(fn () => Setting::get('draw_stream_embed_default') ?: 'https://player.restream.io/?token=…')->columnSpanFull()
                    ->rule(fn () => fn ($a, $v, $fail) => $v && ! CompetitionPresenter::embeddable($v) ? $fail('Use the player address from Restream, YouTube (…/embed/…) or Facebook (…/plugins/video.php…).') : null)
                    ->helperText('So players can watch the draw on the competition page (SOW 2.4). From Restream: the embed player address. Empty uses the default in Settings.'),
                TextInput::make('announce_info')->label('How the winner is announced (optional)')->maxLength(200)->placeholder(fn () => Setting::get('winner_announce_default'))->columnSpanFull(),
            ]),
            Section::make('Skill Question')->description('Optional, off unless switched on (amendment 6). When on, every paid entry must answer it correctly. The right answer is never shown on the site.')
                ->columns(2)->columnSpanFull()->components([
                    Toggle::make('skill_enabled')->label('Ask a skill question on this competition')->default(false)->live()->columnSpanFull(),
                    TextInput::make('skill_question')->label('Question')->maxLength(200)->columnSpanFull()
                        ->visible(fn (Get $get) => (bool) $get('skill_enabled'))
                        ->required(fn (Get $get) => (bool) $get('skill_enabled'))->live(onBlur: true),
                    TagsInput::make('skill_options')->label('Answers (2 to 5)')->visible(fn (Get $get) => (bool) $get('skill_enabled'))->placeholder('Type an answer, then Enter')
                        ->required(fn (Get $get) => filled($get('skill_question')))
                        ->rules(fn (Get $get) => filled($get('skill_question')) ? ['array', 'min:2', 'max:5'] : ['array'])->live(),
                    Select::make('skill_answer')->label('The right answer')->visible(fn (Get $get) => (bool) $get('skill_enabled'))
                        ->options(fn (Get $get) => array_values((array) $get('skill_options')))
                        ->required(fn (Get $get) => filled($get('skill_question'))),
                ]),
            Section::make('Terms')->description('Fixed by Verity when the competition is published: they can’t change after that.')->columns(3)->components([
                Money::input('price_pence', 'Ticket price')->required()->disabled($locked)->live(onBlur: true),
                TextInput::make('max_tickets')->label('Tickets')->integer()->minValue(1)->maxValue(10_000_000)->required()->disabled($locked)->live(onBlur: true),
                TextInput::make('max_per_player')->label('Maximum tickets per player')->integer()->minValue(1)->disabled($locked)
                    ->helperText('Empty for no limit.')->dehydrated(),
                TextInput::make('min_tickets')->label('Minimum tickets per order')->integer()->minValue(1)->default(1)->required()->disabled($locked)
                    ->lte('max_tickets')->helperText('E.g. 100 on a 1p competition for a £1 minimum.'),
                DateTimePicker::make('opens_at')->label('Opens (UK time)')->timezone('Europe/London')->seconds(false)->disabled($locked),
                DateTimePicker::make('closes_at')->label('Closes (UK time)')->timezone('Europe/London')->seconds(false)->required()->disabled($locked)
                    // Disabled fields are still validated: once published (and certainly once closed) the date is fixed, so only a
                    // draft must close in the future, or no other change could be saved after the close.
                    ->rules(fn (?Competition $record) => $record?->verity_ref ? [] : ['after:now']),
                Money::input('cash_alternative_pence', 'Cash alternative'),
                TagsInput::make('presets')->label('Ticket buttons')->placeholder('e.g. 50')->nestedRecursiveRules(['integer', 'min:1'])
                    ->helperText('Quick-pick amounts on the competition page. Empty: 5, 10, 25, 50 (1, 5, 10, 25 for draws).')->columnSpan(2),
                TextInput::make('popular_preset')->label('“Most popular” button')->integer()->minValue(1)->helperText('One of the ticket buttons, or empty.'),
            ]),
            Section::make('Automatic Pricing & Offers')->collapsible()->columnSpanFull()
                ->description('Amendment 5: rules set in advance that change the price, bonus tickets, bundles on offer and (live draws) tickets on sale, by time left, tickets sold or demand. For each setting the first rule that applies wins. The maximum tickets stay as published. Every change while on sale is logged.')
                ->components([
                    Repeater::make('priceRules')->relationship()->orderColumn('sort')->label('Rules')->defaultItems(0)->collapsible()
                        ->itemLabel(fn (array $state) => ($state['name'] ?? 'Rule').(($state['is_active'] ?? true) ? '' : ' (off)'))
                        ->addActionLabel('Add a rule')->columns(3)
                        ->schema([
                            TextInput::make('name')->label('Name players see')->placeholder('Early Bird')->required()->maxLength(80)
                                ->rules([fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                    if (blank($get('price_pence')) && blank($get('bonus_buy')) && blank($get('bundle_tier_ids')) && blank($get('release_pct'))) {
                                        $fail('Give the rule something to change: a price, bonus tickets, bundles or tickets on sale.');
                                    }
                                }]),
                            Toggle::make('is_active')->label('On')->default(true)->inline(false),
                            Select::make('trigger')->label('Applies')->options(CompetitionPriceRule::TRIGGERS)->default('always')->required()->live(),
                            TextInput::make('trigger_value')->label('N')->integer()->minValue(0)
                                ->required(fn (Get $get) => $get('trigger') !== 'always')->visible(fn (Get $get) => $get('trigger') !== 'always'),
                            DateTimePicker::make('starts_at')->label('From (optional)')->timezone('Europe/London'),
                            DateTimePicker::make('ends_at')->label('Until (optional)')->timezone('Europe/London'),
                            Money::input('price_pence', 'Ticket price while it applies (optional)'),
                            TextInput::make('bonus_buy')->label('Buy (optional)')->integer()->minValue(1)->requiredWith('bonus_get'),
                            TextInput::make('bonus_get')->label('Get free')->integer()->minValue(1)->requiredWith('bonus_buy'),
                            CheckboxList::make('bundle_tier_ids')->label('Only these bundles on offer (optional)')->columnSpanFull()->columns(3)->dehydrateStateUsing(fn ($state) => $state ? array_map('intval', $state) : null)
                                ->options(fn () => BundleTier::query()->where('is_active', true)->orderBy('sort_order')->get()->mapWithKeys(fn (BundleTier $t) => [$t->id => $t->displayLabel()])->all()),
                            TextInput::make('release_pct')->label('Live draws: % of tickets on sale (optional)')->integer()->minValue(1)->maxValue(100)->suffix('%')
                                ->helperText('Holds the rest back until a later rule releases them. Free postal entries are never held back.'),
                        ]),
                ]),
            Section::make('Bundles')->description('“Buy X Get Y Free” for live draws. Free tickets are entered exactly like paid ones. Players never see ticket counts.')
                ->visible(fn (Get $get) => $get('type') === 'draw')->columns(3)->components([
                    Toggle::make('bundles_enabled')->label('Sell bundles')->live()->columnSpanFull(),
                    CheckboxList::make('bundle_tier_ids')->label('Bundles offered')->live()
                        ->options(fn () => BundleTier::query()->where('is_active', true)->orderBy('sort_order')->get()->mapWithKeys(fn (BundleTier $t) => [$t->id => $t->displayLabel().' ('.$t->total().' tickets)'])->all())
                        ->columnSpan(2)->helperText('Manage the list under Competitions → Bundles.'),
                    Select::make('featured_bundle_tier_id')->label('Our Pick (preselected)')->live()
                        ->options(fn (Get $get) => BundleTier::query()->whereIn('id', (array) $get('bundle_tier_ids'))->orderBy('sort_order')->get()->mapWithKeys(fn (BundleTier $t) => [$t->id => $t->displayLabel()])->all())
                        ->helperText('Badged “Our Pick” and picked first on the page.'),
                    TextInput::make('max_bundle_share_pct')->label('Biggest bundle, % of tickets')->integer()->minValue(1)->maxValue(100)->default(10)->required()->suffix('%')->live(onBlur: true)
                        ->helperText('A bundle bigger than this share of the tickets is never sold, even if ticked.'),
                    Money::input('prize_cost_pence', 'Prize cost (admin only)')->live(onBlur: true),
                    Text::make(fn (Get $get, ?Competition $record) => self::marginText($get, $record))->columnSpanFull(),
                ]),
            Section::make('Vault Case And Promo Tickets')->description('Whether the vault-case Vault Case may put this draw in a box (prices stay the same as this page), and the most free promo tickets it can give.')
                ->visible(fn (Get $get) => $get('type') === 'draw')->columns(2)->components([
                    Toggle::make('vault_case_enabled')->label('Can go in a Vault Case')->default(true),
                    TextInput::make('vault_case_weight')->label('How often it’s picked')->numeric()->minValue(0)->maxValue(5)->step(0.1)->default(1)->required()
                        ->helperText('1 is normal, 2 twice as often, 0 never. Slow sellers get a boost on top (Settings → Vault Case).'),
                    TextInput::make('promo_ticket_cap_pct')->label('Promo ticket cap (% of tickets)')->numeric()->minValue(0)->maxValue(100)->step(0.5)->default(5)->required()
                        ->live(onBlur: true)
                        ->helperText('Referral voucher tickets and Vault Case bonus tickets together never pass this. Free postal entries don’t count. Players never see the number.'),
                ]),
            // SOW 2.20: optional, and each part is shown or hidden on its own. Worked out only by App\Services\Donations.
            Section::make('Donations')->collapsible()->collapsed()->columns(2)
                ->description('Where you choose to donate: a fixed amount, an amount per ticket sold, and amounts unlocked at sales milestones. You make the donation yourself; the site shows it and the reports record it.')
                ->components([
                    TextInput::make('donation_cause')->label('Who it goes to')->maxLength(120)->placeholder('e.g. Great Ormond Street Hospital Charity')->columnSpanFull(),
                    Money::input('donation_fixed_pence', 'Fixed amount')->dehydrateStateUsing(fn ($state) => $state === null || $state === '' ? 0 : Money::toPence((string) $state)),
                    Money::input('donation_per_ticket_pence', 'Per ticket sold')->dehydrateStateUsing(fn ($state) => $state === null || $state === '' ? 0 : Money::toPence((string) $state)),
                    Repeater::make('donation_milestones')->label('Sales milestones (optional)')->defaultItems(0)->columns(2)->columnSpanFull()
                        ->helperText('For example: when 5,000 tickets are sold, £500 more is donated.')
                        ->schema([
                            TextInput::make('tickets')->label('When this many tickets are sold')->numeric()->integer()->minValue(1)->required(),
                            Money::input('pence', 'Donate this much more')->required(),
                        ]),
                    Money::input('donation_target_pence', 'Target (optional)'),
                    Toggle::make('show_donation')->label('Show the donation on the competition page')->default(false),
                    Toggle::make('show_donation_target')->label('Show the target')->default(true),
                    Toggle::make('show_donation_progress')->label('Show the percentage of the target reached')->default(true),
                    Toggle::make('show_donation_milestones')->label('Show the sales milestones')->default(true)
                        ->helperText('Milestones and a per-ticket amount let players work out tickets sold, even if you hide the percentage sold.'),
                ]),
            Section::make('Prizes')->columns(2)->components([
                TextInput::make('end_prize_name')->label(fn (Get $get) => $get('type') === 'instant' ? 'End prize (optional draw at the close)' : 'Prize')
                    ->required(fn (Get $get) => $get('type') === 'draw')->maxLength(120)->disabled($locked),
                Money::input('end_prize_value_pence', 'Prize value')->disabled($locked),
                TextInput::make('end_prize_count')->label('How many winners')->integer()->minValue(1)->maxValue(Publishing::MAX_END_PRIZES)->default(1)->required()
                    ->disabled($locked)->helperText('Each wins the prize above. One end prize per person: a repeat win is redrawn.'),
                Select::make('end_prize_type')->label('How the end prize is paid')->options(Competition::END_PRIZE_TYPES)->default('physical')->required()->disabled($locked),
                Repeater::make('prizes')->relationship()->label('Instant-win prizes')->visible(fn (Get $get) => $get('type') === 'instant')
                    ->disabled($locked)->orderColumn('sort')->columnSpanFull()->columns(4)->defaultItems(1)
                    ->components([
                        TextInput::make('name')->required()->maxLength(120),
                        Money::input('value_pence', 'Value')->required(),
                        Select::make('type')->options(['site_credit' => 'Site credit', 'cash' => 'Cash', 'physical' => 'Physical (sent by hand)'])->default('site_credit')->required(),
                        TextInput::make('quantity')->integer()->minValue(1)->required(),
                    ])
                    ->helperText('Cash and site credit go to the winner’s winnings balance instantly. Which ticket wins each prize is decided by Verity at publish, from its committed seed.'),
            ]),
        ]);
    }

    /**
     * The worst-case money picture, worked out again as the admin types: every ticket sold in the biggest
     * bundle that may be sold, one order each, with Cashflows' 1.6% + 15p.
     */
    public static function marginText(Get $get, ?Competition $record = null): string
    {
        $price = Money::toPence((string) ($get('price_pence') ?? '0'));
        $tickets = (int) $get('max_tickets');
        $cost = ($c = $get('prize_cost_pence')) !== null && $c !== '' ? Money::toPence((string) $c) : null;
        if ($price < 1 || $tickets < 1) {
            return 'Margin preview: enter the ticket price and number of tickets.';
        }
        $limit = intdiv($tickets * max(1, min(100, (int) ($get('max_bundle_share_pct') ?: 10))), 100);
        $tiers = $get('bundles_enabled') ? BundleTier::query()->whereIn('id', (array) $get('bundle_tier_ids'))->where('is_active', true)->get()
            ->filter(fn (BundleTier $t) => $t->total() <= $limit)->map(fn (BundleTier $t) => ['paid' => $t->paid_qty, 'free' => $t->free_qty])->values()->all() : [];
        $m = Bundles::margin($price, $tickets, $cost, $tiers);
        $line = 'Sell-out on single tickets: '.Money::show($m['singlesRevenuePence'])
            .' · Worst case (all in the biggest bundle): '.Money::show($m['worstRevenuePence']).' less fees '.Money::show($m['worstFeesPence']);
        if ($m['worstProfitPence'] === null) {
            return $line.'. Add the prize cost to see the profit.';
        }
        $profit = ' · Prize '.Money::show($m['prizeCostPence']).' · Worst-case profit '.Money::show($m['worstProfitPence'])
            .' · Break-even '.($m['breakEvenTickets'] === null ? 'never' : number_format($m['breakEvenTickets']).' tickets');

        return $line.$profit.($m['worstProfitPence'] < 0 ? '  ⚠ LOSS in the worst case: use smaller bundles, a lower share limit or a higher price.' : '')
            .self::boxBonusText($get, $record, $price, $tickets, $cost, $tiers);
    }

    /**
     * Promo tickets (referral vouchers + Vault Case bonus, PromoCap): how many so far against the cap, and
     * the worst case if the whole cap is given away on top of the worst bundle mix.
     */
    private static function boxBonusText(Get $get, ?Competition $record, int $price, int $tickets, ?int $cost, array $tiers): string
    {
        $pct = max(0.0, min(100.0, (float) ($get('promo_ticket_cap_pct') ?? 5)));
        $cap = (int) floor($tickets * $pct / 100);
        $used = $record ? PromoCap::used($record) : 0;
        $text = ' · Promo tickets: '.number_format($used).' of cap '.number_format($cap);
        if ($cap === 0 || $tickets <= $cap) {
            return $text;
        }
        $b = Bundles::margin($price, $tickets - $cap, $cost, $tiers);

        return $text.' · Worst case with the whole cap given away: '.Money::show($b['worstRevenuePence'])
            .($b['worstProfitPence'] === null ? '' : ', profit '.Money::show($b['worstProfitPence']).($b['worstProfitPence'] < 0 ? ' ⚠ LOSS' : ''));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('closes_at', 'desc')
            ->columns([
                ImageColumn::make('image')->disk('public')->square(),
                TextColumn::make('title')->searchable()->wrap(),
                TextColumn::make('type')->badge(),
                // Not yet handed to Verity: a draft, whatever its dates say.
                TextColumn::make('status')->badge()->state(fn (Competition $c) => $c->verity_ref === null ? 'draft' : app(CompetitionState::class)->status($c))
                    ->color(fn (string $state) => ['draft' => 'gray', 'live' => 'success', 'scheduled' => 'info', 'sold_out' => 'warning', 'closed' => 'warning', 'drawn' => 'info', 'ended' => 'gray'][$state] ?? 'gray'),
                TextColumn::make('sold')->state(fn (Competition $c) => app(CompetitionState::class)->sold($c).' / '.number_format($c->max_tickets)),
                TextColumn::make('price_pence')->label('Price')->formatStateUsing(fn ($state) => Money::show($state)),
                TextColumn::make('closes_at')->label('Closes')->dateTime('D j M Y, H:i', 'Europe/London')->sortable(),
                TextColumn::make('verity_ref')->label('Verity')->placeholder('Not published')->copyable(),
            ])
            ->filters([SelectFilter::make('type')->options(['instant' => 'Instant win', 'draw' => 'Draw'])])
            ->recordActions([
                EditAction::make(),
                self::publishAction(),
                self::openNowAction(),
                self::previewGameAction(),
            ]);
    }

    public static function publishAction(): Action
    {
        return Action::make('publish')->label('Publish')->icon(Heroicon::OutlinedRocketLaunch)->color('success')
            ->visible(fn (Competition $record) => $record->verity_ref === null)
            ->requiresConfirmation()
            ->modalDescription('Publishing hands the terms and prizes to Verity, which fixes them and commits to the draw. They can’t be changed afterwards.')
            ->action(function (Competition $record) {
                $problems = app(Publishing::class)->problems($record);
                if ($problems) {
                    Notification::make()->danger()->title('Not published')->body(implode(' ', $problems))->send();

                    return;
                }
                app(Publishing::class)->publish($record, auth()->user());
                Notification::make()->success()->title('Published to Verity')->body($record->refresh()->verity_ref)->send();
            });
    }

    /** A published competition with an opening time still to come goes on sale now (Publishing::openNow). */
    public static function openNowAction(): Action
    {
        return Action::make('openNow')->label('Open Now')->icon(Heroicon::OutlinedLockOpen)->color('warning')
            ->visible(fn (Competition $record) => $record->verity_ref !== null && $record->opens_at?->isFuture())
            ->requiresConfirmation()
            ->modalHeading('Open this competition now?')
            ->modalDescription(fn (Competition $record) => 'It is set to open '.$record->opens_at->timezone('Europe/London')->format('D j M, g:ia')
                .'. Opening now puts it on sale straight away (while the sales switch is on). The price, tickets, prizes and closing date stay exactly as published. This can’t be undone.')
            ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(300)])
            ->action(function (Competition $record, array $data) {
                try {
                    app(Publishing::class)->openNow($record, auth()->user(), $data['reason']);
                } catch (\Throwable $e) {
                    Notification::make()->danger()->title('Not opened')->body($e->getMessage())->send();

                    return;
                }
                Notification::make()->success()->title('Open now')->body($record->title.' is on sale.')->send();
            });
    }

    /** Plays this competition's reveal game, in its skin, with made-up tickets (the public /demo page; nothing is bought). */
    public static function previewGameAction(): Action
    {
        return Action::make('previewGame')->label('Preview Game')->icon(Heroicon::OutlinedPlay)->color('info')
            ->visible(fn (Competition $record) => $record->isInstant() && $record->game)
            ->url(fn (Competition $record) => '/demo/'.$record->game.'?'.http_build_query(['skin' => $record->skin ?? 'classic']), shouldOpenInNewTab: true);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCompetitions::route('/'),
            'create' => CreateCompetition::route('/create'),
            'edit' => EditCompetition::route('/{record}/edit'),
        ];
    }
}

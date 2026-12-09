<?php

namespace Tests\Feature;

use App\Http\Presenters\CompetitionPresenter;
use App\Models\Setting;
use Tests\TestCase;

/** SOW 2.4 (9 Dec 2026): each draw can be watched live on its competition page, from an allowed stream player. */
class LiveStreamTest extends TestCase
{
    public function test_only_known_stream_players_are_accepted(): void
    {
        foreach (['https://player.restream.io/?token=abc123', 'https://www.youtube-nocookie.com/embed/xyz', 'https://www.youtube.com/embed/live_stream?channel=UC1',
            'https://www.facebook.com/plugins/video.php?href=https%3A%2F%2Fwww.facebook.com%2Fbrand%2Fvideos%2F1'] as $ok) {
            $this->assertSame($ok, CompetitionPresenter::embeddable($ok), $ok);
        }
        foreach (['http://player.restream.io/?token=a', 'https://evil.example/embed/x', 'https://player.restream.io.evil.example/', 'https://www.youtube.com/watch?v=x',
            'https://www.facebook.com/brand/live', 'https://user@player.restream.io/', 'https://player.restream.io:8443/', 'javascript:alert(1)', ''] as $bad) {
            $this->assertNull(CompetitionPresenter::embeddable($bad), $bad);
        }
    }

    public function test_a_draw_page_gets_its_own_player_or_the_default_and_instant_wins_get_none(): void
    {
        $c = $this->competition('draw', ['stream_embed_url' => 'https://player.restream.io/?token=own']);
        $this->getJson('/api/competitions/'.$c->slug)->assertJsonPath('streamEmbedUrl', 'https://player.restream.io/?token=own');

        Setting::put('draw_stream_embed_default', 'https://player.restream.io/?token=default');
        $d = $this->competition('draw');
        $this->getJson('/api/competitions/'.$d->slug)->assertJsonPath('streamEmbedUrl', 'https://player.restream.io/?token=default');
        $i = $this->competition('instant');
        $this->getJson('/api/competitions/'.$i->slug)->assertJsonPath('streamEmbedUrl', null);
    }
}

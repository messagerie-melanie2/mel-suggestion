<?php

namespace Tests\Feature;

use App\Models\Suggestion;
use App\Models\Vote;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Contrôle de droits sur les votes (audit C2, et M5 pour la liste des votes).
 *
 * DatabaseTransactions annule toutes les écritures à la fin de chaque test.
 */
class VoteAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    private const AGENT = 'agent@example.org';
    private const AUTRE = 'autre@example.org';

    private Suggestion $suggestion;

    protected function setUp(): void
    {
        parent::setUp();
        config(['suggestion.notification' => false]);

        $this->suggestion = new Suggestion([
            'title'          => 'Suggestion au vote',
            'description'    => '<p>Test</p>',
            'user_email'     => 'auteur@example.org',
            'user_firstname' => 'Auteur',
            'user_lastname'  => 'Test',
            'state'          => 'vote',
            'instance'       => config('suggestion.instance'),
        ]);
        $this->suggestion->save();
    }

    private function connecte(string $email): self
    {
        return $this->withSession(['suggestion_user' => json_encode([
            'origin'     => 'mel',
            'name'       => 'Agent Test',
            'email'      => $email,
            'moderator'  => false,
            'anonymised' => false,
        ])]);
    }

    private function vote(string $votant, string $type = 'up'): Vote
    {
        $vote = new Vote([
            'user_email'    => $votant,
            'suggestion_id' => $this->suggestion->id,
            'type'          => $type,
        ]);
        $vote->save();

        return $vote;
    }

    public function test_sans_session_401(): void
    {
        $vote = $this->vote(self::AGENT);

        $this->deleteJson("/api/votes/{$vote->id}")->assertStatus(401);
    }

    public function test_voter_fonctionne(): void
    {
        $this->connecte(self::AGENT)
            ->postJson('/api/votes', ['suggestion_id' => $this->suggestion->id, 'type' => 'up'])
            ->assertSuccessful();

        $this->assertDatabaseHas('votes', [
            'suggestion_id' => $this->suggestion->id,
            'user_email'    => self::AGENT,
        ]);
    }

    public function test_un_agent_ne_peut_pas_modifier_le_vote_d_un_autre(): void
    {
        $vote = $this->vote(self::AUTRE, 'up');

        $this->connecte(self::AGENT)
            ->putJson("/api/votes/{$vote->id}", ['type' => 'down'])
            ->assertStatus(403);

        $this->assertSame('up', $vote->fresh()->type);
    }

    public function test_un_agent_ne_peut_pas_supprimer_le_vote_d_un_autre(): void
    {
        $vote = $this->vote(self::AUTRE);

        $this->connecte(self::AGENT)
            ->deleteJson("/api/votes/{$vote->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('votes', ['id' => $vote->id]);
    }

    public function test_un_agent_peut_modifier_son_vote(): void
    {
        $vote = $this->vote(self::AGENT, 'up');

        $this->connecte(self::AGENT)
            ->putJson("/api/votes/{$vote->id}", ['type' => 'down'])
            ->assertStatus(200);

        $this->assertSame('down', $vote->fresh()->type);
    }

    public function test_un_agent_peut_supprimer_son_vote(): void
    {
        $vote = $this->vote(self::AGENT);

        $this->connecte(self::AGENT)
            ->deleteJson("/api/votes/{$vote->id}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('votes', ['id' => $vote->id]);
    }

    public function test_la_liste_des_votes_n_est_plus_accessible(): void
    {
        $this->vote(self::AUTRE);

        $status = $this->connecte(self::AGENT)->getJson('/api/votes')->status();

        $this->assertContains($status, [404, 405], "Attendu 404 ou 405, obtenu $status");
    }

    public function test_le_detail_d_un_vote_n_est_plus_accessible(): void
    {
        $vote = $this->vote(self::AUTRE);

        $status = $this->connecte(self::AGENT)->getJson("/api/votes/{$vote->id}")->status();

        $this->assertContains($status, [404, 405], "Attendu 404 ou 405, obtenu $status");
    }
}
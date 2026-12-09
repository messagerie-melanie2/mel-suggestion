<?php

namespace Tests\Feature;

use App\Models\Suggestion;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Contrôle de droits sur les suggestions (audit C2).
 *
 * DatabaseTransactions annule toutes les écritures à la fin de chaque test :
 * la base de dev n'est pas modifiée. Ne jamais utiliser RefreshDatabase ici,
 * qui viderait la base.
 */
class SuggestionAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    private const AGENT = 'agent@example.org';
    private const AUTRE = 'autre@example.org';
    private const MODO  = 'modo@example.org';

    protected function setUp(): void
    {
        parent::setUp();
        config(['suggestion.notification' => false]);
    }

    /** Simule un agent connecté, comme le fait DetectAuthContext. */
    private function connecte(string $email, bool $moderator = false): self
    {
        return $this->withSession(['suggestion_user' => json_encode([
            'origin'     => 'mel',
            'name'       => 'Agent Test',
            'email'      => $email,
            'moderator'  => $moderator,
            'anonymised' => false,
        ])]);
    }

    private function suggestion(string $auteur, string $etat = 'moderate', ?string $instance = null): Suggestion
    {
        $suggestion = new Suggestion([
            'title'          => 'Suggestion de test',
            'description'    => '<p>Description de test</p>',
            'user_email'     => $auteur,
            'user_firstname' => 'Agent',
            'user_lastname'  => 'Test',
            'state'          => $etat,
            'instance'       => $instance ?? config('suggestion.instance'),
        ]);
        $suggestion->save();

        return $suggestion;
    }

    private function modification(): array
    {
        return ['title' => 'Titre modifié', 'description' => '<p>Description modifiée</p>'];
    }

    // ───── Identification ─────

    public function test_sans_session_401(): void
    {
        $suggestion = $this->suggestion(self::AGENT);

        $this->putJson("/api/suggestions/{$suggestion->id}", $this->modification())
            ->assertStatus(401);
    }

    public function test_session_sans_email_401(): void
    {
        $suggestion = $this->suggestion(self::AGENT);

        $this->withSession(['suggestion_user' => json_encode(['email' => ''])])
            ->putJson("/api/suggestions/{$suggestion->id}", $this->modification())
            ->assertStatus(401);
    }

    // ───── Changement d'état (modération) ─────

    public function test_un_agent_ne_peut_pas_moderer(): void
    {
        $suggestion = $this->suggestion(self::AGENT);

        $this->connecte(self::AGENT)
            ->putJson("/api/suggestions/state/{$suggestion->id}", ['state' => 'validate'])
            ->assertStatus(403);

        $this->assertSame('moderate', $suggestion->fresh()->state);
    }

    public function test_un_moderateur_peut_moderer(): void
    {
        $suggestion = $this->suggestion(self::AGENT);

        $this->connecte(self::MODO, true)
            ->putJson("/api/suggestions/state/{$suggestion->id}", ['state' => 'vote'])
            ->assertStatus(200);

        $this->assertSame('vote', $suggestion->fresh()->state);
    }

    public function test_etat_inconnu_422(): void
    {
        $suggestion = $this->suggestion(self::AGENT);

        $this->connecte(self::MODO, true)
            ->putJson("/api/suggestions/state/{$suggestion->id}", ['state' => 'nimportequoi'])
            ->assertStatus(422);

        $this->assertSame('moderate', $suggestion->fresh()->state);
    }

    // ───── Modification ─────

    public function test_un_agent_ne_peut_pas_modifier_la_suggestion_d_un_autre(): void
    {
        $suggestion = $this->suggestion(self::AUTRE);

        $this->connecte(self::AGENT)
            ->putJson("/api/suggestions/{$suggestion->id}", $this->modification())
            ->assertStatus(403);

        $this->assertSame('Suggestion de test', $suggestion->fresh()->title);
    }

    public function test_l_auteur_peut_modifier_sa_suggestion_en_moderation(): void
    {
        $suggestion = $this->suggestion(self::AGENT);

        $this->connecte(self::AGENT)
            ->putJson("/api/suggestions/{$suggestion->id}", $this->modification())
            ->assertStatus(200)
            ->assertJsonPath('my_suggestion', true);

        $this->assertSame('Titre modifié', $suggestion->fresh()->title);
    }

    public function test_l_email_est_compare_sans_tenir_compte_de_la_casse(): void
    {
        $suggestion = $this->suggestion(self::AGENT);

        $this->connecte('AGENT@Example.ORG')
            ->putJson("/api/suggestions/{$suggestion->id}", $this->modification())
            ->assertStatus(200);
    }

    public function test_l_auteur_ne_peut_plus_modifier_hors_moderation(): void
    {
        $suggestion = $this->suggestion(self::AGENT, 'vote');

        $this->connecte(self::AGENT)
            ->putJson("/api/suggestions/{$suggestion->id}", $this->modification())
            ->assertStatus(403);
    }

    public function test_un_moderateur_peut_modifier_en_moderation(): void
    {
        $suggestion = $this->suggestion(self::AGENT);

        $this->connecte(self::MODO, true)
            ->putJson("/api/suggestions/{$suggestion->id}", $this->modification())
            ->assertStatus(200);
    }

    public function test_un_moderateur_ne_peut_pas_modifier_hors_moderation(): void
    {
        $suggestion = $this->suggestion(self::AGENT, 'vote');

        $this->connecte(self::MODO, true)
            ->putJson("/api/suggestions/{$suggestion->id}", $this->modification())
            ->assertStatus(403);
    }

    public function test_suggestion_d_une_autre_instance_404(): void
    {
        $suggestion = $this->suggestion(self::AGENT, 'moderate', 'autre-instance');

        $this->connecte(self::AGENT)
            ->putJson("/api/suggestions/{$suggestion->id}", $this->modification())
            ->assertStatus(404);
    }

    // ───── Suppression ─────

    public function test_un_agent_ne_peut_pas_supprimer_la_suggestion_d_un_autre(): void
    {
        $suggestion = $this->suggestion(self::AUTRE);

        $this->connecte(self::AGENT)
            ->deleteJson("/api/suggestions/{$suggestion->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('suggestions', ['id' => $suggestion->id]);
    }

    public function test_l_auteur_peut_supprimer_sa_suggestion_en_moderation(): void
    {
        $suggestion = $this->suggestion(self::AGENT);

        $this->connecte(self::AGENT)
            ->deleteJson("/api/suggestions/{$suggestion->id}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('suggestions', ['id' => $suggestion->id]);
    }

    public function test_un_moderateur_peut_supprimer_une_suggestion_refusee(): void
    {
        $suggestion = $this->suggestion(self::AGENT, 'refused');

        $this->connecte(self::MODO, true)
            ->deleteJson("/api/suggestions/{$suggestion->id}")
            ->assertStatus(200);
    }

    public function test_un_moderateur_ne_peut_pas_supprimer_une_suggestion_au_vote(): void
    {
        $suggestion = $this->suggestion(self::AGENT, 'vote');

        $this->connecte(self::MODO, true)
            ->deleteJson("/api/suggestions/{$suggestion->id}")
            ->assertStatus(403);
    }

    // ───── Lecture d'une suggestion (route supprimée) ─────

    public function test_la_route_show_n_existe_plus(): void
    {
        $suggestion = $this->suggestion(self::AUTRE);

        $status = $this->connecte(self::AGENT)
            ->getJson("/api/suggestions/{$suggestion->id}")
            ->status();

        $this->assertContains($status, [404, 405], "Attendu 404 ou 405, obtenu $status");
    }
}

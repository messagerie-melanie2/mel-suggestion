<?php

namespace Tests\Unit;

use App\Models\Suggestion;
use App\Models\Vote;
use App\Support\CurrentUser;
use Tests\TestCase;

/**
 * Règles d'autorisation de CurrentUser (audit C2), testées sans base de données :
 * les modèles sont construits en mémoire, jamais enregistrés.
 */
class CurrentUserTest extends TestCase
{
    private function user(string $email, bool $moderator = false, ?string $sub = null): object
    {
        $user = (object) ['email' => $email, 'moderator' => $moderator];
        if ($sub !== null) {
            $user->sub = $sub;
        }

        return $user;
    }

    private function suggestion(string $auteur, string $etat): Suggestion
    {
        return new Suggestion(['user_email' => $auteur, 'state' => $etat]);
    }

    // ───── ownsVote ─────

    public function test_ownsVote_reconnait_l_email(): void
    {
        $vote = new Vote(['user_email' => 'agent@example.org']);

        $this->assertTrue(CurrentUser::ownsVote($this->user('agent@example.org'), $vote));
    }

    public function test_ownsVote_ignore_la_casse(): void
    {
        $vote = new Vote(['user_email' => 'Agent@Example.org']);

        $this->assertTrue(CurrentUser::ownsVote($this->user('AGENT@example.ORG'), $vote));
    }

    public function test_ownsVote_reconnait_le_sub_en_mode_oidc_anonymise(): void
    {
        $vote = new Vote(['user_email' => 'sub-123456']);

        $this->assertTrue(CurrentUser::ownsVote($this->user('agent@example.org', false, 'sub-123456'), $vote));
    }

    public function test_ownsVote_refuse_le_vote_d_un_autre(): void
    {
        $vote = new Vote(['user_email' => 'autre@example.org']);

        $this->assertFalse(CurrentUser::ownsVote($this->user('agent@example.org'), $vote));
    }

    public function test_ownsVote_ne_compare_jamais_une_valeur_vide(): void
    {
        // Vote sans votant : n'appartient à personne, même à un utilisateur sans sub
        $vote = new Vote(['user_email' => '']);
        $this->assertFalse(CurrentUser::ownsVote($this->user('agent@example.org'), $vote));

        // sub vide : ne doit pas correspondre à un vote vide
        $this->assertFalse(CurrentUser::ownsVote($this->user('agent@example.org', false, ''), $vote));
    }

    // ───── canEdit ─────

    public function test_canEdit(): void
    {
        $auteur = $this->user('agent@example.org');
        $autre  = $this->user('autre@example.org');
        $modo   = $this->user('modo@example.org', true);

        $this->assertTrue(CurrentUser::canEdit($auteur, $this->suggestion('agent@example.org', 'moderate')));
        $this->assertFalse(CurrentUser::canEdit($auteur, $this->suggestion('agent@example.org', 'vote')));
        $this->assertFalse(CurrentUser::canEdit($autre, $this->suggestion('agent@example.org', 'moderate')));
        $this->assertTrue(CurrentUser::canEdit($modo, $this->suggestion('agent@example.org', 'moderate')));
        $this->assertFalse(CurrentUser::canEdit($modo, $this->suggestion('agent@example.org', 'validate')));
    }

    // ───── canDelete ─────

    public function test_canDelete(): void
    {
        $auteur = $this->user('agent@example.org');
        $autre  = $this->user('autre@example.org');
        $modo   = $this->user('modo@example.org', true);

        $this->assertTrue(CurrentUser::canDelete($auteur, $this->suggestion('agent@example.org', 'moderate')));
        $this->assertFalse(CurrentUser::canDelete($auteur, $this->suggestion('agent@example.org', 'refused')));
        $this->assertFalse(CurrentUser::canDelete($autre, $this->suggestion('agent@example.org', 'moderate')));
        $this->assertTrue(CurrentUser::canDelete($modo, $this->suggestion('agent@example.org', 'moderate')));
        $this->assertTrue(CurrentUser::canDelete($modo, $this->suggestion('agent@example.org', 'refused')));
        $this->assertFalse(CurrentUser::canDelete($modo, $this->suggestion('agent@example.org', 'vote')));
    }
}
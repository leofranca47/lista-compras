<?php

namespace App\Livewire\User;

use App\Livewire\Traits\Alert;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Livewire\Component;

class ConnectedDevices extends Component
{
    use Alert;

    public function render(): View
    {
        return view('livewire.user.connected-devices', [
            'tokens' => $this->activeTokens(),
        ]);
    }

    public function confirmRevoke(string $tokenId): void
    {
        $this->dialog()
            ->question('Revogar dispositivo', 'Tem certeza que deseja revogar o acesso deste dispositivo?')
            ->confirm('Revogar', 'revoke', $tokenId)
            ->cancel('Cancelar')
            ->send();
    }

    public function revoke(string $tokenId): void
    {
        $token = Token::query()
            ->where('user_id', Auth::id())
            ->where('id', $tokenId)
            ->first();

        if ($token === null) {
            return;
        }

        $token->revoke();

        RefreshToken::where('access_token_id', $token->id)
            ->update(['revoked' => true]);

        $this->success('Dispositivo revogado com sucesso.', 'Dispositivo revogado');
    }

    /**
     * @return Collection<int, Token>
     */
    private function activeTokens(): Collection
    {
        $query = Token::query()
            ->with('client')
            ->where('user_id', Auth::id())
            ->where('revoked', false)
            ->where(function ($query): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });

        $skillClientId = config('alexa.client.id');

        if (is_string($skillClientId) && trim($skillClientId) !== '') {
            $query->where('client_id', $skillClientId);
        }

        return $query->orderByDesc('created_at')->get();
    }
}

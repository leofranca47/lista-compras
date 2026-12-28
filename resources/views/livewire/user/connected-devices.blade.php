<div>
    <x-card>
        <x-slot:header>
            Dispositivos conectados / Alexa
        </x-slot:header>

        <div class="mb-4">
            <a href="{{ route('user.profile') }}" class="underline">
                Voltar para o perfil
            </a>
        </div>

        @if($tokens->isEmpty())
            <p>Nenhum dispositivo conectado no momento.</p>
        @else
            <ul class="flex flex-col gap-3">
                @foreach($tokens as $token)
                    <li
                        wire:key="{{ $token->id }}"
                        class="flex items-center justify-between gap-4 border-b pb-2"
                    >
                        <div>
                            <p class="font-semibold">
                                {{ $token->client?->name ?? 'Dispositivo Alexa' }}
                            </p>
                            <p class="text-sm text-gray-500">
                                Conectado em
                                {{ $token->created_at?->format('d/m/Y H:i') }}
                            </p>
                        </div>
                        <x-button
                            color="red"
                            wire:click="confirmRevoke('{{ $token->id }}')"
                        >
                            Revogar
                        </x-button>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>
</div>

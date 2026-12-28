@extends('vendor.passport.layouts.app')

@section('title', 'Autorizar acesso — Lista de Compras')

@section('content')
    <h1>Autorizar acesso</h1>

    <p>
        Olá, {{ $user->name }}. A skill <strong>{{ $client->name }}</strong>
        deseja acessar a sua conta do Lista de Compras.
    </p>

    <p>Esta autorização permitirá que a skill:</p>

    <ul>
        @foreach ($scopes as $scope)
            <li>
                {{ $scope->description }}
                <div class="scope-id">({{ $scope->id }})</div>
            </li>
        @endforeach
    </ul>

    <p>
        Sua senha nunca é compartilhada com a Amazon. Você pode revogar este acesso
        a qualquer momento no seu perfil.
    </p>

    <div class="actions">
        <form method="POST" action="{{ route('passport.authorizations.approve') }}">
            @csrf
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit" class="approve">Autorizar</button>
        </form>

        <form method="POST" action="{{ route('passport.authorizations.deny') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit" class="deny">Negar</button>
        </form>
    </div>
@endsection

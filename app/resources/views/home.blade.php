<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name', 'SAML Lab') }}</title>
</head>
<body>
    <h1>Laboratório SAML</h1>
    @auth
        <p>Autenticado como {{ auth()->user()->name }} ({{ auth()->user()->email }}).</p>
        <p><a href="{{ url('/saml/logout') }}">Sair</a></p>
    @else
        <p><a href="{{ url('/saml/login') }}">Entrar com SAML</a></p>
    @endauth
</body>
</html>

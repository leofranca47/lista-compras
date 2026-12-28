<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Lista de Compras')</title>
    <style>
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f3f4f6;
            color: #111827;
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
        }
        .card {
            width: 100%;
            max-width: 28rem;
            margin: 1.5rem;
            padding: 2rem;
            background: #ffffff;
            border-radius: 0.75rem;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.08);
        }
        .brand {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            margin-bottom: 1.5rem;
            font-size: 1.125rem;
            font-weight: 700;
        }
        h1 {
            margin: 0 0 0.75rem;
            font-size: 1.375rem;
        }
        p {
            line-height: 1.5;
        }
        ul {
            padding-left: 1.25rem;
        }
        li {
            margin-bottom: 0.5rem;
            line-height: 1.4;
        }
        .actions {
            display: flex;
            gap: 0.75rem;
            margin-top: 1.5rem;
        }
        button {
            flex: 1;
            padding: 0.75rem 1rem;
            border: 0;
            border-radius: 0.5rem;
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
        }
        .approve {
            background: #2563eb;
            color: #ffffff;
        }
        .deny {
            background: #e5e7eb;
            color: #111827;
        }
        .scope-id {
            color: #6b7280;
            font-size: 0.875rem;
        }
    </style>
</head>
<body>
    <main class="card">
        <div class="brand">
            <span aria-hidden="true">🛒</span>
            <span>Lista de Compras</span>
        </div>

        @yield('content')
    </main>
</body>
</html>

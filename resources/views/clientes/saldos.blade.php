@extends('layouts.app')

@section('title', 'Saldos Clientes')
@section('breadcrumb', 'Clientes / Saldos Clientes')

@section('content')

{{-- Page Header --}}
<div class="page-header shadow-premium" style="margin-bottom: 20px; padding: 18px 24px; background: var(--grad-surface); border-radius: var(--radius-xl); border: 1px solid var(--glass-border); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px;">
    <div class="page-header-content" style="display:flex; gap:16px; align-items:center;">
        <div class="page-header-icon shadow-premium" style="background: rgba(16,185,129,0.15); border: 1px solid rgba(16,185,129,0.3); color: #34d399;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
        </div>
        <div>
            <h1 class="page-title" style="margin:0;">Saldos Clientes</h1>
        </div>
    </div>
</div>

{{-- En blanco: contenido pendiente. --}}

@endsection

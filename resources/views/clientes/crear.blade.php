@extends('layouts.app')

@section('title', 'Nuevo Cliente')
@section('breadcrumb', 'Nuevo Cliente')

@section('content')

<div style="width: 100%; margin: 0 auto 30px auto;">

    {{-- Header --}}
    <div class="page-header shadow-premium" style="margin-bottom: 24px; padding: 20px 30px; background: var(--grad-surface); border-radius: var(--radius-xl); border: 1px solid var(--glass-border); display: flex; justify-content: space-between; align-items: center;">
        <div style="display: flex; gap: 20px; align-items: center;">
            <div style="width: 48px; height: 48px; background: rgba(99,102,241,0.15); border: 1px solid rgba(99,102,241,0.3); color: #818cf8; border-radius: 12px; display: flex; align-items: center; justify-content: center;">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" width="24" height="24"><path d="M12 5v14M5 12h14"/></svg>
            </div>
            <div>
                <h1 class="page-title" style="margin:0; font-size: 24px;">Nuevo Cliente</h1>
                <p style="color: var(--text-secondary); margin:4px 0 0; font-size: 14px;">Se creará en <strong style="color: #34d399;">todas las sucursales activas</strong> automáticamente</p>
            </div>
        </div>
        <a href="{{ route('clientes.index') }}" class="btn btn--ghost" style="border: 1px solid var(--border); padding: 10px 20px;">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.5" style="margin-right: 8px;"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
            Volver
        </a>
    </div>

    @if($errors->any())
        <div style="background: rgba(239,68,68,0.1); border: 1px solid rgba(239,68,68,0.3); border-radius: 10px; padding: 14px 18px; margin-bottom: 20px;">
            <ul style="margin: 0; padding-left: 20px; color: var(--rose); font-size: 13px;">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form action="{{ route('clientes.store') }}" method="POST" id="form-crear-cliente">
        @csrf

        <div class="glass-card shadow-premium" style="padding: 40px; border-radius: 20px;">

            {{-- SECCIÓN: Identificación --}}
            <div class="section-card">
                <h3 style="margin: 0 0 24px; font-size: 14px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: #818cf8; display: flex; align-items: center; gap: 8px;">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
                    Identificación
                </h3>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 20px;">
                    @if($campos->where('campo','rfc')->first()!== null)
                    <div>
                        {{-- Tipo de persona (casillas junto a la etiqueta RFC): define el formato de captura, igual que la máscara de Magic
                             "____-______-___". Moral: 3 letras, un espacio y sin primer guion ("ABC 010101-XY1"), se guarda "ABC 010101XY1".
                             Física: 4 letras ("GUFC-430315-TH8"), se guarda "GUFC430315TH8". --}}
                        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:8px;">
                            <label class="modal-label" for="rfc" style="margin-bottom:0;">RFC *</label>
                            <label style="display:inline-flex; align-items:center; gap:3px; font-size:11px; color:var(--text-secondary); cursor:pointer; white-space:nowrap;">
                                <input type="checkbox" name="tipo_persona" value="fisica" class="tipo-persona" {{ old('tipo_persona') === 'fisica' ? 'checked' : '' }} style="width:12px; height:12px; margin:0; accent-color:#818cf8;">
                                Persona física
                            </label>
                            <label style="display:inline-flex; align-items:center; gap:3px; font-size:11px; color:var(--text-secondary); cursor:pointer; white-space:nowrap;">
                                <input type="checkbox" name="tipo_persona" value="moral" class="tipo-persona" {{ old('tipo_persona') === 'moral' ? 'checked' : '' }} style="width:12px; height:12px; margin:0; accent-color:#818cf8;">
                                Persona moral
                            </label>
                        </div>
                        <input type="text" name="rfc" id="rfc" value="{{ old('rfc') }}" maxlength="15" class="modal-input" style="text-transform:uppercase;" placeholder="Primero elige física o moral" required>
                    </div>
                    <script>
                    (function () {
                        const rfc = document.getElementById('rfc');
                        const tipos = document.querySelectorAll('.tipo-persona');
                        if (!rfc || !tipos.length) return;

                        const tipoActual = () => { const t = document.querySelector('.tipo-persona:checked'); return t ? t.value : null; };

                        // Máscara de Magic: 4 posiciones de letras, 6 de fecha, 3 de homoclave.
                        // La moral deja la 4a posición en blanco. Los guiones solo se ponen si ya hay algo después,
                        // para que borrar funcione normal.
                        function formatear() {
                            const tipo = tipoActual();
                            rfc.readOnly = !tipo;
                            rfc.placeholder = tipo === 'moral' ? 'ABC 010101-XY1' : (tipo === 'fisica' ? 'ABCD-010101-XY1' : 'Primero elige física o moral');
                            if (!tipo) return;
                            const letras = tipo === 'moral' ? 3 : 4;
                            const limpio = rfc.value.toUpperCase().replace(/[^A-ZÑ&0-9]/g, '').slice(0, letras + 9);
                            const partes = [limpio.slice(0, letras), limpio.slice(letras, letras + 6), limpio.slice(letras + 6)];
                            let txt = partes[0];
                            if (partes[1]) txt += (tipo === 'moral' ? ' ' : '-') + partes[1];
                            if (partes[2]) txt += '-' + partes[2];
                            rfc.value = txt;
                        }

                        // Se comportan como opción única: marcar una desmarca la otra.
                        tipos.forEach(function (chk) {
                            chk.addEventListener('change', function () {
                                if (chk.checked) tipos.forEach(function (o) { if (o !== chk) o.checked = false; });
                                formatear();
                                if (chk.checked) rfc.focus();
                            });
                        });
                        rfc.addEventListener('input', formatear);
                        formatear();
                    })();
                    </script>
                    @endif
                    @if($campos->where('campo','razon_social')->first()!== null)
                    <div style="grid-column: span 2;">
                        <label class="modal-label">Razón Social *</label>
                        <input type="text" name="razon_social" value="{{ old('razon_social') }}" maxlength="255" class="modal-input" required>
                    </div>
                    @endif
                    @if($campos->where('campo','status')->first()!== null)
                    <div>
                        <label class="modal-label">Estatus *</label>
                        <select name="status" class="modal-input">
                            <option value="A" {{ old('status','A') === 'A' ? 'selected' : '' }}>Activo</option>
                            <option value="I" {{ old('status') === 'I' ? 'selected' : '' }}>Inactivo</option>
                        </select>
                    </div>
                    @endif
                    @if($campos->where('campo','regimen_fiscal')->first()!== null)
                    <div>
                        <label class="modal-label">Régimen Fiscal * <span style="font-weight:400; opacity:0.7;">(CFDI 4.0)</span></label>
                        <select name="regimen_fiscal" class="modal-input" required>
                            <option value="">Seleccione Régimen Fiscal...</option>
                            @foreach($catalogs['regimenes'] as $key => $desc)
                                <option value="{{ $key }}" {{ old('regimen_fiscal') == $key ? 'selected' : '' }}>
                                    {{ $key }} - {{ $desc }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                    @if($campos->where('campo','fecha_alta')->first()!== null)
                    <div>
                        <label class="modal-label">Fecha de Alta (hoy)</label>
                        {{-- Cliente nuevo: siempre la fecha de hoy; el servidor la fija aunque llegue otra (BUG-09) --}}
                        <input type="date" name="fecha_alta" value="{{ now()->toDateString() }}" readonly style="opacity:0.6; cursor:not-allowed;" tabindex="-1" class="modal-input">
                    </div>
                    @endif
                    @if($campos->where('campo','giro_principal')->first()!== null)
                    <div>
                        <label class="modal-label">Giro Principal</label>
                        <select name="giro_principal" class="modal-input">
                            <option value="">Seleccione Giro Principal...</option>
                            @foreach($catalogs['giros'] as $key => $desc)
                                <option value="{{ $key }}" {{ old('giro_principal') == $key ? 'selected' : '' }}>
                                    {{ $desc }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                </div>
            </div>

            {{-- SECCIÓN: Dirección --}}
            @if(collect(['calle','exterior','interior','colonia','cod_postal','ciudad','municipio'])->contains(fn($f) => $campos->where('campo',$f)->first()!== null))
            <div class="section-card">
                <h3 style="margin: 0 0 24px; font-size: 14px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: #818cf8; display: flex; align-items: center; gap: 8px;">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
                    Dirección
                </h3>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px;">
                    @if($campos->where('campo','calle')->first()!== null)
                    <div style="grid-column: span 2;">
                        <label class="modal-label">Calle</label>
                        <input type="text" name="calle" value="{{ old('calle') }}" maxlength="70" class="modal-input">
                    </div>
                    @endif
                    @if($campos->where('campo','exterior')->first()!== null)
                    <div><label class="modal-label">No. Exterior</label><input type="text" name="exterior" value="{{ old('exterior') }}" maxlength="10" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','interior')->first()!== null)
                    <div><label class="modal-label">No. Interior</label><input type="text" name="interior" value="{{ old('interior') }}" maxlength="10" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','colonia')->first()!== null)
                    <div><label class="modal-label">Colonia</label><input type="text" name="colonia" value="{{ old('colonia') }}" maxlength="60" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','cod_postal')->first()!== null)
                    <div><label class="modal-label">Código Postal * <span style="font-weight:400; opacity:0.7;">(CFDI 4.0)</span></label><input type="text" inputmode="numeric" pattern="[0-9]{5}" maxlength="5" title="5 dígitos, por ejemplo 04100" name="cod_postal" value="{{ old('cod_postal') }}" class="modal-input" required></div>
                    @endif
                    @if($campos->where('campo','ciudad')->first()!== null)
                    <div>
                        <label class="modal-label">País (Ubicación)</label>
                        <select name="ubicacion" id="pais-select" class="modal-input">
                            <option value="">Seleccione País...</option>
                            @foreach($catalogs['paises'] as $key => $name)
                                <option value="{{ $key }}" {{ old('ubicacion') == $key ? 'selected' : '' }}>
                                    {{ $name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="modal-label">Estado</label>
                        <select id="estado-select" class="modal-input" disabled>
                            <option value="">Seleccione Estado...</option>
                            @foreach($catalogs['estados'] as $key => $name)
                                <option value="{{ $key }}">{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="modal-label">Ciudad</label>
                        <select name="ciudad" id="ciudad-select" class="modal-input" disabled>
                            <option value="">Seleccione Ciudad...</option>
                            @foreach($catalogs['ciudades'] as $key => $c)
                                <option value="{{ $key }}" {{ old('ciudad') == $key ? 'selected' : '' }}>
                                    {{ $c['nombre'] }} ({{ $key }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                    @if($campos->where('campo','municipio')->first()!== null)
                    <div>
                        <label class="modal-label">Municipio</label>
                        <input type="text" name="municipio" id="municipio-input" value="{{ old('municipio') }}" maxlength="30" class="modal-input">
                    </div>
                    @endif
                </div>
            </div>
            @endif

            {{-- SECCIÓN: Contacto --}}
            @if(collect(['email','telefono1','telefono2','telefono3','fax','representante'])->contains(fn($f) => $campos->where('campo',$f)->first()!== null))
            <div class="section-card">
                <h3 style="margin: 0 0 24px; font-size: 14px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: #818cf8; display: flex; align-items: center; gap: 8px;">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07A19.5 19.5 0 0 1 4.69 12 19.79 19.79 0 0 1 1.61 3.29 2 2 0 0 1 3.58 1h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9a16 16 0 0 0 6.91 6.91l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
                    Contacto
                </h3>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px;">
                    @if($campos->where('campo','email')->first()!== null)
                    <div style="grid-column: 1 / -1; background: rgba(255,255,255,0.015); border: 1px dashed rgba(255,255,255,0.1); border-radius: 10px; padding: 14px 16px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; flex-wrap: wrap; gap: 8px;">
                            <div>
                                <label class="modal-label" style="margin-bottom: 2px;">Correos Electrónicos (Email)</label>
                                <span style="font-size: 11px; color: #94a3b8;">
                                    El 1º se sincroniza a PowerSales; todos se guardan en las sucursales.
                                </span>
                            </div>
                            <button type="button" id="btn-add-email" onclick="agregarCorreoCrear()"
                                    style="display: inline-flex; align-items: center; gap: 5px; padding: 6px 12px; font-size: 12px; font-weight: 700; color: #818cf8; background: rgba(99, 102, 241, 0.12); border: 1px solid rgba(99, 102, 241, 0.3); border-radius: 8px; cursor: pointer; transition: all 0.2s;">
                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                                <span>Agregar correo</span>
                            </button>
                        </div>
                        <div id="emails-container" style="display: flex; flex-direction: column; gap: 8px;">
                            @php
                                $valEmails = old('emails');
                                if (empty($valEmails)) {
                                    $oldSingle = old('email');
                                    $valEmails = $oldSingle ? preg_split('/[,;]+/', $oldSingle, -1, PREG_SPLIT_NO_EMPTY) : [''];
                                }
                            @endphp
                            @foreach($valEmails as $idx => $m)
                            <div class="email-row" style="display: flex; gap: 8px; align-items: center;">
                                <div style="flex: 1; position: relative;">
                                    <input type="email" name="emails[]" value="{{ trim($m) }}" maxlength="255"
                                           placeholder="{{ $idx === 0 ? 'ejemplo@correo.com (Correo principal / PowerSales)' : 'correo.adicional@empresa.com' }}"
                                           class="modal-input" style="width: 100%;">
                                </div>
                                @if($idx > 0)
                                <button type="button" onclick="this.closest('.email-row').remove();" title="Eliminar correo"
                                        style="display: inline-flex; align-items: center; justify-content: center; width: 42px; height: 42px; border-radius: 8px; background: rgba(239, 68, 68, 0.1); border: 1px solid rgba(239, 68, 68, 0.25); color: #f87171; cursor: pointer; flex-shrink: 0; transition: all 0.2s;">
                                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                </button>
                                @endif
                            </div>
                            @endforeach
                        </div>
                        <script>
                        function agregarCorreoCrear() {
                            const container = document.getElementById('emails-container');
                            if (!container) return;
                            const count = container.querySelectorAll('.email-row').length + 1;
                            const row = document.createElement('div');
                            row.className = 'email-row';
                            row.style.cssText = 'display: flex; gap: 8px; align-items: center;';
                            row.innerHTML = `
                                <div style="flex: 1; position: relative;">
                                    <input type="email" name="emails[]" maxlength="255"
                                           placeholder="correo.${count}@empresa.com"
                                           class="modal-input" style="width: 100%;">
                                </div>
                                <button type="button" onclick="this.closest('.email-row').remove();" title="Eliminar correo"
                                        style="display: inline-flex; align-items: center; justify-content: center; width: 42px; height: 42px; border-radius: 8px; background: rgba(239, 68, 68, 0.1); border: 1px solid rgba(239, 68, 68, 0.25); color: #f87171; cursor: pointer; flex-shrink: 0; transition: all 0.2s;">
                                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                </button>
                            `;
                            container.appendChild(row);
                            const inp = row.querySelector('input');
                            if (inp) inp.focus();
                        }
                        </script>
                    </div>
                    @endif
                    @if($campos->where('campo','telefono1')->first()!== null)
                    <div><label class="modal-label">Teléfono 1</label><input type="text" name="telefono1" value="{{ old('telefono1') }}" maxlength="15" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','telefono2')->first()!== null)
                    <div><label class="modal-label">Teléfono 2</label><input type="text" name="telefono2" value="{{ old('telefono2') }}" maxlength="15" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','telefono3')->first()!== null)
                    <div><label class="modal-label">Teléfono 3</label><input type="text" name="telefono3" value="{{ old('telefono3') }}" maxlength="15" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','fax')->first()!== null)
                    <div><label class="modal-label">Fax</label><input type="text" name="fax" value="{{ old('fax') }}" maxlength="15" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','representante')->first()!== null)
                    <div><label class="modal-label">Representante</label><input type="text" name="representante" value="{{ old('representante') }}" maxlength="60" class="modal-input"></div>
                    @endif
                </div>
            </div>
            @endif

            {{-- SECCIÓN: Crédito --}}
            @if(collect(['vendedor','dias_pago','condicion_pago','dias_credito','limite_credito','cta_contable'])->contains(fn($f) => $campos->where('campo',$f)->first() !== null))
            <div class="section-card">
                <h3 style="margin: 0 0 24px; font-size: 14px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: #818cf8; display: flex; align-items: center; gap: 8px;">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                    Crédito y Condiciones
                </h3>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px;">
                    @if($campos->where('campo','vendedor')->first() !== null)
                    <div><label class="modal-label">Vendedor</label><input type="text" name="vendedor" value="{{ old('vendedor') }}" maxlength="6" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','dias_pago')->first() !== null)
                    <div><label class="modal-label">Días de Pago</label><input type="text" name="dias_pago" value="{{ old('dias_pago') }}" maxlength="6" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','condicion_pago')->first() !== null)
                    <div>
                        <label class="modal-label">Condición de Pago</label>
                        <select name="condicion_pago" class="modal-input">
                            @php($selCond = strtoupper(old('condicion_pago', 'CONT')))
                            @foreach($catalogs['condiciones_pago'] ?? ['CONT' => 'CONTADO (CONT)', 'CRE' => 'CRÉDITO (CRE)'] as $val => $lbl)
                                <option value="{{ $val }}" {{ $selCond === $val ? 'selected' : '' }}>{{ $lbl }}</option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                    @if($campos->where('campo','dias_credito')->first() !== null)
                    <div><label class="modal-label">Días de Crédito</label><input type="number" min="0" step="1" name="dias_credito" value="{{ old('dias_credito', 0) }}" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','limite_credito')->first() !== null)
                    <div><label class="modal-label">Límite de Crédito</label><input type="number" min="0" step="0.01" name="limite_credito" value="{{ old('limite_credito', 0) }}" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','cta_contable')->first() !== null)
                    <div><label class="modal-label">Cuenta Contable</label><input type="text" name="cta_contable" value="{{ old('cta_contable') }}" maxlength="14" class="modal-input"></div>
                    @endif
                </div>
            </div>
            @endif

            {{-- SECCIÓN: Control / Opciones Adicionales --}}
            @if(collect(['documentos','codigo_contpaq','modificar_fpmpfac','id_opcion_bloqueo','sync','prefijo_descripcion','id_sugar'])->contains(fn($f) => $campos->where('campo',$f)->first() !== null))
            <div class="section-card">
                <h3 style="margin: 0 0 24px; font-size: 14px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: #818cf8; display: flex; align-items: center; gap: 8px;">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                    Control y Opciones Adicionales
                </h3>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px;">
                    @if($campos->where('campo','documentos')->first() !== null)
                    <div style="grid-column: span 2;"><label class="modal-label">Documentos</label><input type="text" name="documentos" value="{{ old('documentos') }}" maxlength="255" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','codigo_contpaq')->first() !== null)
                    <div><label class="modal-label">Código Contpaq</label><input type="number" min="0" step="1" name="codigo_contpaq" value="{{ old('codigo_contpaq', 0) }}" class="modal-input"></div>
                    @endif
                    @if($campos->where('campo','modificar_fpmpfac')->first() !== null)
                    <div><label class="modal-label">Modificar FPMPFac</label>
                        <select name="modificar_fpmpfac" class="modal-input">
                            <option value="0" {{ (string) old('modificar_fpmpfac', '0') === '0' ? 'selected' : '' }}>0 - No</option>
                            <option value="1" {{ (string) old('modificar_fpmpfac') === '1' ? 'selected' : '' }}>1 - Sí</option>
                        </select>
                    </div>
                    @endif
                    @if($campos->where('campo','id_opcion_bloqueo')->first() !== null)
                    <div>
                        <label class="modal-label">Opción Bloqueo</label>
                        <select name="id_opcion_bloqueo" class="modal-input">
                            @php($selBloqueo = (int) (old('id_opcion_bloqueo') ?? 0))
                            @foreach($catalogs['bloqueos'] as $key => $desc)
                                <option value="{{ $key }}" {{ $selBloqueo == $key ? 'selected' : '' }}>
                                    {{ $desc }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                    @if($campos->where('campo','clasificacion')->first() !== null)
                    <div>
                        <label class="modal-label">Clasificación</label>
                        <select name="clasificacion" class="modal-input">
                            <option value="">Seleccione Clasificación...</option>
                            @foreach($catalogs['clasificaciones'] as $key => $desc)
                                <option value="{{ $key }}" {{ old('clasificacion') == $key ? 'selected' : '' }}>
                                    {{ $desc }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                    @if($campos->where('campo','sync')->first() !== null)
                    <div><label class="modal-label">Sync</label>
                        <select name="sync" class="modal-input">
                            <option value="0" {{ (string) old('sync', '0') === '0' ? 'selected' : '' }}>0 - No</option>
                            <option value="1" {{ (string) old('sync') === '1' ? 'selected' : '' }}>1 - Sí</option>
                        </select>
                    </div>
                    @endif
                    @if($campos->where('campo','prefijo_descripcion')->first() !== null)
                    <div><label class="modal-label">Prefijo Descripción</label>
                        <select name="prefijo_descripcion" class="modal-input">
                            <option value="0" {{ (string) old('prefijo_descripcion', '0') === '0' ? 'selected' : '' }}>0 - No</option>
                            <option value="1" {{ (string) old('prefijo_descripcion') === '1' ? 'selected' : '' }}>1 - Sí</option>
                        </select>
                    </div>
                    @endif
                    @if($campos->where('campo','id_sugar')->first() !== null)
                    <div><label class="modal-label">ID Sugar</label><input type="text" name="id_sugar" value="{{ old('id_sugar') }}" maxlength="36" class="modal-input"></div>
                    @endif
                </div>
            </div>
            @endif

            {{-- Botones --}}
            <div style="margin-top: 40px; padding-top: 30px; border-top: 1px solid var(--border); display: flex; justify-content: flex-end; gap: 16px;">
                <a href="{{ route('clientes.index') }}" class="btn btn--ghost" style="padding: 12px 24px;">Cancelar</a>
                <button type="submit" class="btn btn--primary shadow-premium" style="background: var(--grad-premium); padding: 14px 48px; font-weight: 800; font-size: 15px;">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.5" style="margin-right: 10px;"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
                    Crear en Todas las Sucursales
                </button>
            </div>
        </div>
    </form>
</div>

<style>
.modal-label { font-size:11px; font-weight:800; color:var(--text-secondary); display:block; margin-bottom:8px; text-transform: uppercase; letter-spacing: 0.08em; }
.modal-input { width:100%; background:var(--bg-root); border:1px solid var(--border); padding:12px 16px; border-radius:10px; color:white; font-size:14px; transition: all 0.2s; box-sizing: border-box; }
.modal-input:focus { border-color:#818cf8; outline:none; box-shadow:0 0 0 4px rgba(99,102,241,0.15); }
.modal-input option { background: #1a1d27; color: white; }
.section-card { background: rgba(255,255,255,0.02); border: 1px solid var(--border); border-radius: 14px; padding: 28px; margin-bottom: 28px; }
.section-card:last-of-type { margin-bottom: 0; }
</style>

@push('scripts')
<script>
document.getElementById('form-crear-cliente').addEventListener('submit', async function(e) {
    e.preventDefault();
    const form = this;
    if (!form.checkValidity()) {
        form.reportValidity();
        return;
    }

    Swal.fire({
        title: 'Creando cliente...',
        text: 'Replicando en todas las sucursales y sincronizando con PowerSales.',
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
    });

    try {
        const formData = new FormData(form);
        const res = await fetch(form.action, {
            method: 'POST',
            body: formData,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            }
        });

        if (res.redirected) {
            window.location.href = res.url;
            return;
        }

        let data = null;
        try {
            data = await res.json();
        } catch (jsonErr) {}

        if (res.ok && data && data.success && data.sync_modal && window.renderUnidataSyncModal) {
            window.renderUnidataSyncModal(data.sync_modal, () => {
                window.location.href = data.redirect || "{{ route('clientes.index') }}";
            });
        } else if (res.status === 409 && data && data.cliente_existente) {
            mostrarClienteExistente(data.cliente_existente);
        } else if (!res.ok && res.status === 422 && data && data.errors) {
            const errList = Object.values(data.errors).flat().map(e => `<li>${e}</li>`).join('');
            Swal.fire({
                icon: 'error',
                title: 'Campos requeridos incompletos',
                html: `<ul style="text-align:left; font-size:13px; color:#f87171; margin:0; padding-left:18px;">${errList}</ul>`,
                background: '#0f172a',
                color: '#fff',
                confirmButtonColor: '#6366f1'
            });
        } else {
            Swal.fire({
                icon: 'error',
                title: 'Error al registrar',
                text: (data && data.message) ? data.message : 'Ocurrió un error al procesar el cliente.',
                background: '#0f172a',
                color: '#fff',
                confirmButtonColor: '#6366f1'
            });
        }
    } catch (err) {
        Swal.fire({
            icon: 'error',
            title: 'Error de conexión',
            text: err.message || 'No se pudo conectar con el servidor para registrar el cliente.',
            background: '#0f172a',
            color: '#fff',
            confirmButtonColor: '#6366f1'
        });
    }
});

// Escapa texto para insertarlo en HTML (la razón social puede traer < > & o comillas)
function escapeHtml(texto) {
    const div = document.createElement('div');
    div.textContent = texto ?? '';
    return div.innerHTML;
}

// Aviso cuando ya existe un cliente con el mismo RFC o la misma razón social.
// "Cancelar" deja al usuario en el formulario con sus datos capturados.
function mostrarClienteExistente(c) {
    const porRfc = c.coincide.includes('rfc');
    const porRazon = c.coincide.includes('razon_social');
    const coincideEn = [porRfc ? 'RFC' : null, porRazon ? 'razón social' : null].filter(Boolean).join(' y ');

    // Solo coincide la razón social: puede ser otra persona con el mismo nombre
    const notaOtraPersona = (!porRfc && porRazon)
        ? `<p style="margin:14px 0 0; font-size:12px; color:#fbbf24;">Si es <strong>otra persona o empresa</strong>, no se puede registrar con la misma razón social: las sucursales no lo permiten. Contacta al administrador.</p>`
        : '';
    const notaSinRfc = !c.edit_url
        ? `<p style="margin:14px 0 0; font-size:12px; color:#fbbf24;">El cliente existente no tiene RFC, no se puede abrir para editar. Contacta al administrador.</p>`
        : '';

    Swal.fire({
        icon: 'warning',
        title: 'Ya existe un cliente con estos datos',
        html: `<div style="text-align:left; font-size:13px;">
                <p style="margin:0 0 6px;"><strong>RFC:</strong> ${escapeHtml(c.rfc || '(sin RFC)')}</p>
                <p style="margin:0 0 6px;"><strong>Razón social:</strong> ${escapeHtml(c.razon_social)}</p>
                <p style="margin:0 0 6px;"><strong>Coincide en:</strong> ${escapeHtml(coincideEn)}</p>
                <p style="margin:0;"><strong>Encontrado en:</strong> ${escapeHtml(c.origen)}</p>
                <p style="margin:14px 0 0; color:#cbd5e1;">Puedes revisarlo y actualizar sus datos. El RFC y la razón social no se pueden cambiar.</p>
                ${notaOtraPersona}${notaSinRfc}
               </div>`,
        showConfirmButton: !!c.edit_url,
        confirmButtonText: 'Ver / actualizar cliente',
        showCancelButton: true,
        cancelButtonText: 'Cancelar',
        background: '#0f172a',
        color: '#fff',
        confirmButtonColor: '#6366f1'
    }).then(r => {
        if (r.isConfirmed && c.edit_url) {
            window.location.href = c.edit_url;
        }
    });
}

const ciudadesMap = @json($catalogs['ciudades']);
const paisSelect = document.getElementById('pais-select');
const estadoSelect = document.getElementById('estado-select');
const ciudadSelect = document.getElementById('ciudad-select');
const municipioInput = document.getElementById('municipio-input');

// Guardar opciones originales para filtrado
const originalStates = Array.from(estadoSelect?.options || []).slice(1);
const originalCities = Array.from(ciudadSelect?.options || []).slice(1);

function updateStates() {
    if (!paisSelect || !estadoSelect) return;
    const selectedPais = paisSelect.value;
    
    estadoSelect.value = '';
    estadoSelect.disabled = !selectedPais;
    if (ciudadSelect) {
        ciudadSelect.value = '';
        ciudadSelect.disabled = true;
    }
    
    if (!selectedPais) return;
    
    const allowedStates = new Set();
    for (const code in ciudadesMap) {
        if (ciudadesMap[code].pais === selectedPais) {
            allowedStates.add(ciudadesMap[code].estado);
        }
    }
    
    estadoSelect.innerHTML = '<option value="">Seleccione Estado...</option>';
    originalStates.forEach(opt => {
        if (allowedStates.has(opt.value)) {
            estadoSelect.appendChild(opt.cloneNode(true));
        }
    });
}

function updateCities() {
    if (!estadoSelect || !ciudadSelect) return;
    const selectedEstado = estadoSelect.value;
    
    ciudadSelect.value = '';
    ciudadSelect.disabled = !selectedEstado;
    
    if (!selectedEstado) return;
    
    const allowedCities = new Set();
    for (const code in ciudadesMap) {
        if (ciudadesMap[code].estado === selectedEstado && ciudadesMap[code].pais === paisSelect.value) {
            allowedCities.add(code);
        }
    }
    
    ciudadSelect.innerHTML = '<option value="">Seleccione Ciudad...</option>';
    originalCities.forEach(opt => {
        if (allowedCities.has(opt.value)) {
            ciudadSelect.appendChild(opt.cloneNode(true));
        }
    });
}

paisSelect?.addEventListener('change', updateStates);
estadoSelect?.addEventListener('change', updateCities);

ciudadSelect?.addEventListener('change', function() {
    const val = this.value;
    if (val && ciudadesMap[val] && municipioInput) {
        municipioInput.value = ciudadesMap[val].nombre.substring(0, 30);
    }
});

// Trigger inicial por si hay old values
if (paisSelect && paisSelect.value) {
    const savedEstado = "{{ old('ciudad') ? (isset($catalogs['ciudades'][old('ciudad')]) ? $catalogs['ciudades'][old('ciudad')]['estado'] : '') : '' }}";
    const savedCiudad = "{{ old('ciudad') }}";
    
    paisSelect.removeEventListener('change', updateStates);
    estadoSelect.removeEventListener('change', updateCities);
    
    const selectedPais = paisSelect.value;
    const allowedStates = new Set();
    for (const code in ciudadesMap) {
        if (ciudadesMap[code].pais === selectedPais) {
            allowedStates.add(ciudadesMap[code].estado);
        }
    }
    estadoSelect.innerHTML = '<option value="">Seleccione Estado...</option>';
    originalStates.forEach(opt => {
        if (allowedStates.has(opt.value)) {
            estadoSelect.appendChild(opt.cloneNode(true));
        }
    });
    estadoSelect.disabled = false;
    estadoSelect.value = savedEstado;
    
    if (savedEstado) {
        const allowedCities = new Set();
        for (const code in ciudadesMap) {
            if (ciudadesMap[code].estado === savedEstado && ciudadesMap[code].pais === selectedPais) {
                allowedCities.add(code);
            }
        }
        ciudadSelect.innerHTML = '<option value="">Seleccione Ciudad...</option>';
        originalCities.forEach(opt => {
            if (allowedCities.has(opt.value)) {
                ciudadSelect.appendChild(opt.cloneNode(true));
            }
        });
        ciudadSelect.disabled = false;
        ciudadSelect.value = savedCiudad;
    }
    
    paisSelect.addEventListener('change', updateStates);
    estadoSelect.addEventListener('change', updateCities);
}

// Botón dinámico para agregar múltiples correos
document.getElementById('btn-add-email')?.addEventListener('click', function() {
    const container = document.getElementById('emails-container');
    const count = container.querySelectorAll('.email-row').length + 1;
    const row = document.createElement('div');
    row.className = 'email-row';
    row.style.cssText = 'display: flex; gap: 8px; align-items: center;';
    row.innerHTML = `
        <div style="flex: 1; position: relative;">
            <input type="email" name="emails[]" maxlength="255"
                   placeholder="correo.${count}@empresa.com"
                   class="modal-input" style="width: 100%;">
        </div>
        <button type="button" onclick="this.closest('.email-row').remove();" title="Eliminar correo"
                style="display: inline-flex; align-items: center; justify-content: center; width: 42px; height: 42px; border-radius: 8px; background: rgba(239, 68, 68, 0.1); border: 1px solid rgba(239, 68, 68, 0.25); color: #f87171; cursor: pointer; flex-shrink: 0; transition: all 0.2s;">
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
    `;
    container.appendChild(row);
    row.querySelector('input').focus();
});
</script>
@endpush

@endsection

/* Lógica del frontend: JavaScript vanilla, sin dependencias. */
(() => {
  'use strict';

  const $ = (id) => document.getElementById(id);

  const pantallaInicio   = $('pantalla-inicio');
  const pantallaPregunta = $('pantalla-pregunta');
  const btnPracticar     = $('btn-practicar');
  const btnRepasar       = $('btn-repasar');
  const btnMenu          = $('btn-menu');
  const btnSiguiente     = $('btn-siguiente');
  const mensajeInicio    = $('mensaje-inicio');
  const marcadorInicio   = $('marcador-inicio');
  const marcador         = $('marcador');
  const modoEtiqueta     = $('modo-etiqueta');
  const textoPregunta    = $('texto-pregunta');
  const materiaEl        = $('materia');
  const contOpciones     = $('opciones');
  const feedback         = $('feedback');

  const btnTodas       = $('btn-todas');
  const panelTodas     = $('panel-todas');
  const listaTodas     = $('todas-lista');
  const totalTodas     = $('todas-total');
  const filtroTodas    = $('todas-filtro');
  const btnCerrarTodas = $('btn-cerrar-todas');

  // Plan oficial del examen: 80 preguntas
  const PLAN_EXAMEN = [
    { materia: 'Derecho Constitucional',         cantidad: 12 },
    { materia: 'Derecho Registral',              cantidad: 40 },
    { materia: 'Derecho Administrativo',         cantidad: 8  },
    { materia: 'Derecho Notarial',               cantidad: 4  },
    { materia: 'Derecho Societario y Mercantil', cantidad: 16 },
  ];
  const TOTAL_EXAMEN = 80;

  const estado = {
    modo: 'practica',   // 'practica' | 'repaso'
    preguntaId: null,
    respondida: false,
    ocupado: false,
    aciertos: 0,
    fallos: 0,
    // Para el examen de 80 preguntas
    preguntasExamen: [],   // array de preguntas ya armadas y barajadas
    indice: 0,             // 0..79
    respuestasExamen: [],  // [{ id, materia, acertada: bool }]
  };

  let todasCache = [];

  async function api(url, opciones) {
    let respuesta;
    try {
      respuesta = await fetch(url, opciones);
    } catch (e) {
      const err = new Error('No se pudo conectar con el servidor.');
      err.status = 0;
      throw err;
    }
    let datos = null;
    try { datos = await respuesta.json(); } catch (e) {}
    if (!respuesta.ok) {
      const err = new Error((datos && datos.error) || 'Error del servidor (' + respuesta.status + ')');
      err.status = respuesta.status;
      err.codigo = datos && datos.codigo;
      throw err;
    }
    return datos;
  }

  function barajar(lista) {
    const copia = lista.slice();
    for (let i = copia.length - 1; i > 0; i--) {
      const j = Math.floor(Math.random() * (i + 1));
      [copia[i], copia[j]] = [copia[j], copia[i]];
    }
    return copia;
  }

  function actualizarMarcador() {
    const texto = 'Aciertos: ' + estado.aciertos + ' | Fallos: ' + estado.fallos;
    marcador.textContent = texto;
    marcadorInicio.textContent = 'Esta sesión → ' + texto;
    marcadorInicio.hidden = (estado.aciertos + estado.fallos) === 0;
  }

  function mostrarMensajeInicio(texto) {
    mensajeInicio.textContent = texto;
    mensajeInicio.hidden = !texto;
  }

  // ---------------------------------------------------------------- Inicio

  async function cargarErrores() {
    try {
      const datos = await api('/api/errores.php');
      const total = Number(datos.total) || 0;
      if (total > 0) {
        btnRepasar.disabled = false;
        btnRepasar.textContent = 'Repasar errores (' + total + ')';
      } else {
        btnRepasar.disabled = true;
        btnRepasar.textContent = 'Sin errores 🎉';
      }
    } catch (e) {
      btnRepasar.disabled = true;
      btnRepasar.textContent = 'Repasar errores';
      mostrarMensajeInicio(e.message);
    }
  }

  function irAlMenu(mensaje) {
    pantallaPregunta.hidden = true;
    pantallaInicio.hidden = false;
    mostrarMensajeInicio(mensaje || '');
    actualizarMarcador();
    cargarErrores();
    btnPracticar.focus();
  }

  // ------------------------------------------- Armar examen de 80 preguntas

  async function armarExamen() {
    // 1. Pedir todas las preguntas (ya lo tenemos o lo cargamos desde /api/todas.php)
    if (todasCache.length === 0) {
      try {
        const data = await api('/api/todas.php');
        todasCache = data.preguntas || [];
      } catch (e) {
        irAlMenu('No se pudieron cargar las preguntas: ' + e.message);
        return;
      }
    }

    const seleccion = [];
    for (const bloque of PLAN_EXAMEN) {
      const deMateria = todasCache.filter(
        (p) => (p.materia || '').trim().toLowerCase() === bloque.materia.trim().toLowerCase()
      );
      const mezcladas = barajar(deMateria);
      // Si no hubiera suficientes de una materia, completamos con lo que haya
      const elegidas = mezcladas.slice(0, bloque.cantidad);
      seleccion.push(...elegidas);
    }

    // Si por falta de datos no llegó a 80, completamos con preguntas aleatorias de cualquier materia
    if (seleccion.length < TOTAL_EXAMEN) {
      const idsUsados = new Set(seleccion.map((p) => p.id));
      const resto = barajar(todasCache.filter((p) => !idsUsados.has(p.id)));
      const faltan = TOTAL_EXAMEN - seleccion.length;
      seleccion.push(...resto.slice(0, faltan));
    }

    if (seleccion.length === 0) {
      irAlMenu('No hay preguntas disponibles en la base de datos.');
      return;
    }

    // Barajar el orden global del examen
    estado.preguntasExamen = barajar(seleccion);
    estado.indice = 0;
    estado.respuestasExamen = [];
    estado.aciertos = 0;
    estado.fallos = 0;
    estado.modo = 'practica';
    actualizarMarcador();
    mostrarMensajeInicio('');
    pintarPreguntaExamen();
  }

  function pintarPreguntaExamen() {
    const p = estado.preguntasExamen[estado.indice];
    if (!p) {
      mostrarResultadosExamen();
      return;
    }

    estado.preguntaId = p.id;
    estado.respondida = false;

    pantallaInicio.hidden = true;
    pantallaPregunta.hidden = false;

    modoEtiqueta.textContent = `Práctica · Pregunta ${estado.indice + 1} de ${estado.preguntasExamen.length}`;
    textoPregunta.textContent = p.texto;
    materiaEl.textContent = p.materia ? 'Materia: ' + p.materia : '';
    materiaEl.hidden = !p.materia;
    feedback.hidden = true;
    feedback.className = 'feedback';
    feedback.textContent = '';
    btnSiguiente.hidden = true;
    contOpciones.textContent = '';

    const lista = barajar(Object.entries(p.opciones));
    lista.forEach(([clave, texto], i) => {
      const boton = document.createElement('button');
      boton.type = 'button';
      boton.className = 'opcion';
      boton.dataset.clave = clave;

      const num = document.createElement('span');
      num.className = 'num';
      num.textContent = String(i + 1);

      const cuerpo = document.createElement('span');
      cuerpo.className = 'cuerpo';
      cuerpo.textContent = texto;

      boton.append(num, cuerpo);
      boton.addEventListener('click', () => responderExamen(clave));
      contOpciones.appendChild(boton);
    });

    window.scrollTo(0, 0);
  }

  async function responderExamen(clave) {
    if (estado.respondida || estado.ocupado) return;
    estado.ocupado = true;

    const botones = Array.from(contOpciones.querySelectorAll('.opcion'));
    botones.forEach((b) => { b.disabled = true; });

    const p = estado.preguntasExamen[estado.indice];

    try {
      const r = await api('/api/responder.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: estado.preguntaId, elegida: clave }),
      });

      estado.respondida = true;
      const elegido = botones.find((b) => b.dataset.clave === clave);

      if (r.acierto) {
        estado.aciertos++;
        elegido.classList.add('correcta');
        feedback.className = 'feedback ok';
        feedback.textContent = '✅ Correcto';
      } else {
        estado.fallos++;
        elegido.classList.add('incorrecta');
        const correcto = botones.find((b) => b.dataset.clave === r.correcta);
        if (correcto) correcto.classList.add('correcta');
        feedback.className = 'feedback mal';
        feedback.textContent = '❌ Incorrecto. La correcta era: ' + r.texto_correcta;
      }

      estado.respuestasExamen.push({
        id: p.id,
        materia: p.materia || 'Sin materia',
        acertada: !!r.acierto,
      });

      feedback.hidden = false;
      actualizarMarcador();

      btnSiguiente.hidden = false;
      btnSiguiente.textContent = (estado.indice + 1 >= estado.preguntasExamen.length)
        ? 'Ver resultados'
        : 'Siguiente pregunta';
      btnSiguiente.focus();
    } catch (e) {
      feedback.className = 'feedback mal';
      feedback.textContent = e.message;
      feedback.hidden = false;
      botones.forEach((b) => { b.disabled = false; });
    } finally {
      estado.ocupado = false;
    }
  }

  function avanzarExamen() {
    estado.indice++;
    if (estado.indice >= estado.preguntasExamen.length) {
      mostrarResultadosExamen();
    } else {
      pintarPreguntaExamen();
    }
  }

  function mostrarResultadosExamen() {
    pantallaPregunta.hidden = true;
    pantallaInicio.hidden = false;

    const total   = estado.respuestasExamen.length;
    const bien    = estado.aciertos;
    const mal     = estado.fallos;
    const pct     = total > 0 ? Math.round((bien / total) * 100) : 0;

    // Desglose por materia
    const porMateria = {};
    estado.respuestasExamen.forEach((r) => {
      if (!porMateria[r.materia]) {
        porMateria[r.materia] = { total: 0, bien: 0, mal: 0 };
      }
      porMateria[r.materia].total++;
      if (r.acertada) porMateria[r.materia].bien++;
      else porMateria[r.materia].mal++;
    });

    let desglose = '<ul style="margin:8px 0 0 18px;">';
    Object.entries(porMateria).forEach(([mat, d]) => {
      desglose += `<li><strong>${mat}:</strong> ${d.bien} correctas, <strong style="color:#b91c1c;">${d.mal} incorrectas</strong> (de ${d.total})</li>`;
    });
    desglose += '</ul>';

    mensajeInicio.innerHTML =
      `<strong>Resultado del cuestionario (${total} preguntas):</strong><br>` +
      `✅ Correctas: <strong>${bien}</strong> · ❌ Incorrectas: <strong style="color:#b91c1c;">${mal}</strong> · Nota: <strong>${pct}%</strong><br>` +
      `<strong>Errores por materia:</strong>${desglose}`;
    mensajeInicio.hidden = false;

    // Refrescar contador de errores acumulados para el botón Repasar
    cargarErrores();
    btnPracticar.focus();
  }

  // ------------------------------------------------ Repaso de errores

  async function cargarPreguntaRepaso() {
    if (estado.ocupado) return;
    estado.ocupado = true;

    try {
      const p = await api('/api/repaso.php');
      estado.preguntaId = p.id;
      estado.respondida = false;

      pantallaInicio.hidden = true;
      pantallaPregunta.hidden = false;

      modoEtiqueta.textContent = 'Repaso de errores';
      textoPregunta.textContent = p.texto;
      materiaEl.textContent = p.materia ? 'Materia: ' + p.materia : '';
      materiaEl.hidden = !p.materia;
      feedback.hidden = true;
      feedback.className = 'feedback';
      feedback.textContent = '';
      btnSiguiente.hidden = true;
      contOpciones.textContent = '';

      const lista = barajar(Object.entries(p.opciones));
      lista.forEach(([clave, texto], i) => {
        const boton = document.createElement('button');
        boton.type = 'button';
        boton.className = 'opcion';
        boton.dataset.clave = clave;

        const num = document.createElement('span');
        num.className = 'num';
        num.textContent = String(i + 1);

        const cuerpo = document.createElement('span');
        cuerpo.className = 'cuerpo';
        cuerpo.textContent = texto;

        boton.append(num, cuerpo);
        boton.addEventListener('click', () => responderRepaso(clave));
        contOpciones.appendChild(boton);
      });

      window.scrollTo(0, 0);
    } catch (e) {
      if (e.status === 404) {
        irAlMenu('No te quedan errores pendientes por repasar. ¡Buen trabajo! 🎉');
      } else {
        irAlMenu(e.message);
      }
    } finally {
      estado.ocupado = false;
    }
  }

  async function responderRepaso(clave) {
    if (estado.respondida || estado.ocupado) return;
    estado.ocupado = true;

    const botones = Array.from(contOpciones.querySelectorAll('.opcion'));
    botones.forEach((b) => { b.disabled = true; });

    try {
      const r = await api('/api/responder.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: estado.preguntaId, elegida: clave }),
      });

      estado.respondida = true;
      const elegido = botones.find((b) => b.dataset.clave === clave);

      if (r.acierto) {
        estado.aciertos++;
        elegido.classList.add('correcta');
        feedback.className = 'feedback ok';
        feedback.textContent = '✅ Correcto';
      } else {
        estado.fallos++;
        elegido.classList.add('incorrecta');
        const correcto = botones.find((b) => b.dataset.clave === r.correcta);
        if (correcto) correcto.classList.add('correcta');
        feedback.className = 'feedback mal';
        feedback.textContent = '❌ Incorrecto. La correcta era: ' + r.texto_correcta;
      }
      feedback.hidden = false;
      actualizarMarcador();

      btnSiguiente.hidden = false;
      btnSiguiente.textContent = 'Siguiente pregunta';
      btnSiguiente.focus();
    } catch (e) {
      feedback.className = 'feedback mal';
      feedback.textContent = e.message;
      feedback.hidden = false;
      botones.forEach((b) => { b.disabled = false; });
    } finally {
      estado.ocupado = false;
    }
  }

  // ------------------------------------------------ Ver todas las preguntas

  function escapeHtml(s) {
    return String(s ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function renderTodas(filtro = '') {
    if (!listaTodas) return;
    const f = filtro.trim().toLowerCase();
    const visibles = f
      ? todasCache.filter((p) =>
          (p.texto || '').toLowerCase().includes(f) ||
          (p.materia || '').toLowerCase().includes(f))
      : todasCache;

    if (totalTodas) totalTodas.textContent = String(visibles.length);

    listaTodas.innerHTML = visibles.map((p) => `
      <article class="pregunta-item">
        <header class="pregunta-meta">
          <span class="badge">${escapeHtml(p.materia || 'Sin materia')}</span>
          <span class="id">#${escapeHtml(p.id)}</span>
        </header>
        <p class="pregunta-texto">${escapeHtml(p.texto)}</p>
        <ul class="opciones">
          ${['a','b','c','d'].map((k) => `
            <li class="${k === p.correcta ? 'correcta' : ''}">
              <strong>${k.toUpperCase()}.</strong> ${escapeHtml(p.opciones?.[k] ?? '')}
              ${k === p.correcta ? '<span class="marca">✔ Correcta</span>' : ''}
            </li>`).join('')}
        </ul>
      </article>
    `).join('');
  }

  async function cargarTodas() {
    if (!listaTodas) return;
    try {
      const data = await api('/api/todas.php');
      todasCache = data.preguntas || [];
      renderTodas(filtroTodas ? filtroTodas.value : '');
    } catch (e) {
      listaTodas.innerHTML = `<p class="error">${escapeHtml(e.message)}</p>`;
    }
  }

  if (btnTodas && panelTodas) {
    btnTodas.addEventListener('click', async () => {
      panelTodas.hidden = false;
      if (todasCache.length === 0) await cargarTodas();
      panelTodas.scrollIntoView({ behavior: 'smooth' });
    });
  }

  if (btnCerrarTodas && panelTodas) {
    btnCerrarTodas.addEventListener('click', () => {
      panelTodas.hidden = true;
    });
  }

  if (filtroTodas) {
    filtroTodas.addEventListener('input', () => renderTodas(filtroTodas.value));
  }

  // ---------------------------------------------------------------- Eventos

  btnPracticar.addEventListener('click', () => armarExamen());
  btnRepasar.addEventListener('click', () => {
    estado.modo = 'repaso';
    estado.aciertos = 0;
    estado.fallos = 0;
    actualizarMarcador();
    mostrarMensajeInicio('');
    cargarPreguntaRepaso();
  });

  btnSiguiente.addEventListener('click', () => {
    if (estado.modo === 'practica') {
      avanzarExamen();
    } else {
      cargarPreguntaRepaso();
    }
  });

  btnMenu.addEventListener('click', () => irAlMenu(''));

  // Arranque
  actualizarMarcador();
  cargarErrores();
})();
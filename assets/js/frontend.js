(function () {
  const root = document.getElementById('ba-atelier-app');
  if (!root) {
    return;
  }

  const config = window.baAtelier || {};
  const state = {
    view: 'landing',
    mode: '',
    history: [],
    suggestions: [],
    brief: '',
    readyForConcepts: false,
    attachmentId: 0,
    attachmentUrl: '',
    note: '',
    concepts: [],
    selectedConceptIndex: -1,
    renderingImages: false,
    tailoringMeasurements: {},
    tailoringNote: '',
    tailoringPhotoUrl: '',
    tailoringPhotoName: '',
    busy: false,
    error: ''
  };

  function escapeHtml(value) {
    return String(value || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function setState(next) {
    Object.assign(state, next);
    render();
  }

  function postJson(path, body) {
    return fetch(config.restUrl + path, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': config.nonce || ''
      },
      body: JSON.stringify(body || {})
    }).then(async (response) => {
      const data = await response.json().catch(() => ({}));
      if (!response.ok) {
        throw new Error(data.message || 'Request failed');
      }
      return data;
    });
  }

  function uploadFile(file) {
    const formData = new FormData();
    formData.append('file', file);

    return fetch(config.restUrl + 'upload', {
      method: 'POST',
      headers: {
        'X-WP-Nonce': config.nonce || ''
      },
      body: formData
    }).then(async (response) => {
      const data = await response.json().catch(() => ({}));
      if (!response.ok) {
        throw new Error(data.message || 'Upload failed');
      }
      return data;
    });
  }

  function getSelectedConcept() {
    return state.selectedConceptIndex >= 0 ? state.concepts[state.selectedConceptIndex] : null;
  }

  function collectMeasurements(stage) {
    const values = {};

    stage.querySelectorAll('input[name^="ba_measurements["]').forEach((input) => {
      const match = input.name.match(/^ba_measurements\[(.+)\]$/);
      if (!match || !input.value) {
        return;
      }

      values[match[1]] = input.value;
    });

    return values;
  }

  function syncTailoringDraftFromDom() {
    const stage = root.querySelector('[data-ba-tailoring-stage]');
    if (!stage) {
      return;
    }

    const nextMeasurements = collectMeasurements(stage);
    const noteInput = stage.querySelector('#ba_customization_note');

    state.tailoringMeasurements = nextMeasurements;
    state.tailoringNote = noteInput ? noteInput.value : state.tailoringNote;
  }

  function ensureHiddenMeasurementInput(stage, key) {
    const hiddenRoot = stage.querySelector('[data-tailoring-hidden-inputs]');
    if (!hiddenRoot) {
      return null;
    }

    let input = hiddenRoot.querySelector(`input[name="ba_measurements[${key}]"]`);
    if (!input) {
      input = document.createElement('input');
      input.type = 'hidden';
      input.name = `ba_measurements[${key}]`;
      hiddenRoot.appendChild(input);
    }

    return input;
  }

  function hydrateTailoringStage(stage) {
    Object.entries(state.tailoringMeasurements).forEach(([key, value]) => {
      const field = stage.querySelector(`[data-target="BackGirl_svg__${key}"]`);
      const hidden = ensureHiddenMeasurementInput(stage, key);

      if (hidden) {
        hidden.value = value;
      }

      if (field) {
        field.dataset.value = value;
        const labelEl = field.querySelector('.field-label');
        if (labelEl) {
          labelEl.innerHTML = `${field.dataset.label}: <span class="value">${escapeHtml(value)}"</span>`;
        }
      }
    });

    const noteInput = stage.querySelector('#ba_customization_note');
    if (noteInput) {
      noteInput.value = state.tailoringNote || '';
    }
  }

  function initTailoringStage() {
    const stage = root.querySelector('[data-ba-tailoring-stage]');
    if (!stage) {
      return;
    }

    hydrateTailoringStage(stage);

    const fields = stage.querySelectorAll('.field');
    const frontModel = stage.querySelector('#BackGirl_svg__d_long_with_sleeves_front');
    const backModel = stage.querySelector('#BackGirl_svg__d_long_with_sleeves_back');
    const modal = stage.querySelector('.measurement-modal');

    fields.forEach((field) => {
      const svg = stage.querySelector(`#${field.dataset.target}`);
      if (svg) {
        svg.classList.add('svg-measure');

        const on = () => {
          field.classList.add('active');
          svg.classList.add('active');
        };

        const off = () => {
          field.classList.remove('active');
          svg.classList.remove('active');
        };

        field.addEventListener('mouseenter', on);
        field.addEventListener('mouseleave', off);
        svg.addEventListener('mouseenter', on);
        svg.addEventListener('mouseleave', off);
      }

      field.addEventListener('mouseenter', () => {
        if (!frontModel || !backModel) {
          return;
        }

        if (field.classList.contains('back-measure')) {
          frontModel.style.opacity = '0';
          backModel.style.opacity = '1';
        } else {
          frontModel.style.opacity = '1';
          backModel.style.opacity = '0';
        }
      });
    });

    stage.querySelector('.tailoring')?.addEventListener('mouseleave', () => {
      if (!frontModel || !backModel) {
        return;
      }

      frontModel.style.opacity = '1';
      backModel.style.opacity = '0';
    });

    if (!modal) {
      return;
    }

    const modalTitle = modal.querySelector('.modal-title');
    const modalMedia = modal.querySelector('.modal-media');
    const modalInput = modal.querySelector('.modal-input');
    const modalUnit = modal.querySelector('.modal-unit');
    const modalSave = modal.querySelector('.modal-save');
    const modalClose = modal.querySelector('.modal-close');
    const rangeDisplay = modal.querySelector('.range-display');

    let activeField = null;
    let currentUnit = 'in';
    let valueInInches = null;

    const cmToIn = (cm) => +(cm / 2.54).toFixed(1);
    const inToCm = (inch) => +(inch * 2.54).toFixed(1);

    fields.forEach((field) => {
      field.addEventListener('click', () => {
        activeField = field;
        currentUnit = 'in';
        valueInInches = field.dataset.value ? parseFloat(field.dataset.value) : null;

        modalTitle.textContent = field.dataset.label;
        modalUnit.textContent = 'in';
        modalInput.value = field.dataset.value || '';

        const minValue = field.dataset.min ? parseFloat(field.dataset.min) : null;
        const maxValue = field.dataset.max ? parseFloat(field.dataset.max) : null;
        let rangeText = '';

        if (minValue !== null && maxValue !== null) {
          rangeText = `Valid range: ${minValue}" - ${maxValue}"`;
        } else if (minValue !== null) {
          rangeText = `Minimum: ${minValue}"`;
        } else if (maxValue !== null) {
          rangeText = `Maximum: ${maxValue}"`;
        }

        if (rangeDisplay) {
          rangeDisplay.textContent = rangeText;
          rangeDisplay.style.display = rangeText ? 'block' : 'none';
        }

        if (modalMedia) {
          modalMedia.innerHTML = '';
        }

        modal.querySelectorAll('.unit-toggle button').forEach((button) => {
          button.classList.toggle('active', button.dataset.unit === 'in');
        });

        modal.hidden = false;
      });
    });

    modalClose?.addEventListener('click', () => {
      modal.hidden = true;
      activeField = null;
    });

    modal.querySelector('.modal-overlay')?.addEventListener('click', () => {
      modal.hidden = true;
      activeField = null;
    });

    modal.querySelectorAll('.unit-toggle button').forEach((button) => {
      button.addEventListener('click', () => {
        if (button.classList.contains('active')) {
          return;
        }

        modal.querySelectorAll('.unit-toggle button').forEach((item) => item.classList.remove('active'));
        button.classList.add('active');

        const newUnit = button.dataset.unit;
        if (valueInInches !== null) {
          modalInput.value = newUnit === 'cm' ? inToCm(valueInInches) : valueInInches;
        }

        currentUnit = newUnit;
        modalUnit.textContent = newUnit;
      });
    });

    modalInput?.addEventListener('input', () => {
      const value = parseFloat(modalInput.value);
      if (Number.isNaN(value)) {
        return;
      }

      valueInInches = currentUnit === 'in' ? value : cmToIn(value);
    });

    modalSave?.addEventListener('click', () => {
      if (!activeField || valueInInches === null) {
        return;
      }

      const minValue = activeField.dataset.min ? parseFloat(activeField.dataset.min) : null;
      const maxValue = activeField.dataset.max ? parseFloat(activeField.dataset.max) : null;

      if (minValue !== null && valueInInches < minValue) {
        window.alert(`Minimum value for ${activeField.dataset.label} is ${minValue}"`);
        return;
      }

      if (maxValue !== null && valueInInches > maxValue) {
        window.alert(`Maximum value for ${activeField.dataset.label} is ${maxValue}"`);
        return;
      }

      const key = activeField.dataset.target.replace('BackGirl_svg__', '');
      const hidden = ensureHiddenMeasurementInput(stage, key);
      const value = String(valueInInches);

      if (hidden) {
        hidden.value = value;
      }

      activeField.dataset.value = value;
      const labelEl = activeField.querySelector('.field-label');
      if (labelEl) {
        labelEl.innerHTML = `${activeField.dataset.label}: <span class="value">${escapeHtml(value)}"</span>`;
      }

      state.tailoringMeasurements[key] = value;
      modal.hidden = true;
      activeField = null;
    });
  }

  async function renderConceptImages(concepts) {
    if (!Array.isArray(concepts) || !concepts.length) {
      return;
    }

    setState({ renderingImages: true });

    const nextConcepts = state.concepts.slice();

    for (let index = 0; index < concepts.length; index += 1) {
      const concept = concepts[index];
      let data;

      try {
        data = await postJson('render', {
          image_prompt: concept.image_prompt,
          attachment_id: state.attachmentId
        });
      } catch (error) {
        data = {
          image_url: '',
          error: error.message || 'Unable to generate dress image.'
        };
      }

      if (!nextConcepts[index]) {
        continue;
      }

      nextConcepts[index] = Object.assign({}, nextConcepts[index], {
        image_url: data.image_url || '',
        attachment_id: data.attachment_id || 0,
        error: data.error || ''
      });

      setState({
        concepts: nextConcepts.slice(),
        renderingImages: index < concepts.length - 1
      });
    }
  }

  function modeCopy(mode) {
    if (mode === 'conversation') {
      return {
        eyebrow: 'Atelier Conversation',
        title: 'Tell me about your day',
        intro: "Welcome. I'm so pleased you're here. Before we begin sketching, let me ask - when and where will your wedding take place? Even the season tells me something about the gown that wants to find you.",
        suggestions: [
          'A summer garden wedding',
          'A winter chapel ceremony',
          'Beachside at sunset',
          'An autumn vineyard',
          'A grand ballroom',
          'Intimate elopement'
        ]
      };
    }

    if (mode === 'reference') {
      return {
        eyebrow: 'Upload a gown you adore',
        title: 'From a Reference',
        description: 'A photograph of a dress you love, from a magazine, a designer, or anywhere.',
        placeholder: 'Tell the stylist what to preserve, reinvent, or avoid.'
      };
    }

    return {
      eyebrow: 'Refine an idea you have',
      title: 'From a Sketch',
      description: 'A pencil drawing, a mood-board, a Pinterest collage - anything that captures the feeling.',
      placeholder: 'Describe the feeling, silhouette, and any details you want translated into couture.'
    };
  }

  function resetTailoringState() {
    state.selectedConceptIndex = -1;
    state.tailoringMeasurements = {};
    state.tailoringNote = '';
    state.tailoringPhotoUrl = '';
    state.tailoringPhotoName = '';
  }

  function openMode(mode) {
    const copy = modeCopy(mode);
    const history = mode === 'conversation'
      ? [{ role: 'assistant', content: copy.intro }]
      : [];

    setState({
      view: 'atelier',
      mode,
      history,
      suggestions: copy.suggestions || [],
      brief: '',
      readyForConcepts: false,
      attachmentId: 0,
      attachmentUrl: '',
      note: '',
      concepts: [],
      selectedConceptIndex: -1,
      tailoringMeasurements: {},
      tailoringNote: '',
      tailoringPhotoUrl: '',
      tailoringPhotoName: '',
      busy: false,
      error: ''
    });
  }

  function sendMessage(message) {
    const content = String(message || '').trim();
    if (!content || state.busy) {
      return;
    }

    const nextHistory = state.history.concat([{ role: 'user', content }]);
    setState({ busy: true, error: '', history: nextHistory, suggestions: [] });

    postJson('chat', {
      mode: state.mode,
      history: nextHistory,
      attachment_id: state.attachmentId
    }).then((data) => {
      const assistantMessage = {
        role: 'assistant',
        content: data.reply || ''
      };
      const updatedHistory = nextHistory.concat([assistantMessage]);
      const readyForConcepts = !!data.ready_for_concepts;
      const brief = data.brief || state.brief;

      setState({
        busy: false,
        history: updatedHistory,
        suggestions: data.suggestions || [],
        readyForConcepts,
        brief
      });

      if (state.mode === 'conversation' && readyForConcepts) {
        generateConcepts({
          brief,
          history: updatedHistory
        });
      }
    }).catch((error) => {
      setState({ busy: false, error: error.message || 'Unable to continue the conversation.' });
    });
  }

  function generateConcepts(options) {
    const settings = options || {};

    if (state.busy) {
      return;
    }

    const history = Array.isArray(settings.history) ? settings.history : state.history;
    const brief = settings.brief || state.brief || state.note || history
      .filter((item) => item.role === 'user')
      .map((item) => item.content)
      .join('\n');

    if (!brief.trim()) {
      setState({ error: 'Add a little more direction before generating dress images.' });
      return;
    }

    resetTailoringState();

    setState({ busy: true, error: '', concepts: [], brief });

    postJson('concepts', {
      mode: state.mode,
      history,
      brief,
      attachment_id: state.attachmentId
    }).then((data) => {
      const concepts = data.concepts || [];

      setState({
        busy: false,
        brief: data.brief || brief,
        concepts,
        view: 'results'
      });

      renderConceptImages(concepts);
    }).catch((error) => {
      setState({ busy: false, error: error.message || 'Unable to generate dress images.' });
    });
  }

  function openTailoring(index) {
    const concept = state.concepts[index];
    if (!concept || !concept.image_url) {
      return;
    }

    setState({
      view: 'tailoring',
      selectedConceptIndex: index,
      busy: false,
      error: ''
    });
  }

  function uploadTailoringPhoto(file) {
    syncTailoringDraftFromDom();
    setState({
      busy: true,
      error: ''
    });

    uploadFile(file).then((data) => {
      setState({
        busy: false,
        tailoringPhotoUrl: data.url || '',
        tailoringPhotoName: file.name || ''
      });
    }).catch((error) => {
      setState({
        busy: false,
        error: error.message || 'Unable to upload customization photo.'
      });
    });
  }

  function submitTailoredSelection() {
    const concept = getSelectedConcept();
    if (!concept) {
      setState({ error: 'Select a concept before continuing.' });
      return;
    }

    syncTailoringDraftFromDom();

    setState({
      busy: true,
      error: ''
    });

    postJson('add-to-cart', {
      mode: state.mode,
      brief: state.brief,
      concept,
      measurements: state.tailoringMeasurements,
      customization_note: state.tailoringNote,
      customization_photo: state.tailoringPhotoUrl
    }).then((data) => {
      window.location.href = data.checkout_url || data.cart_url || config.checkoutUrl || '/';
    }).catch((error) => {
      setState({
        busy: false,
        error: error.message || 'Unable to add the tailored dress to cart.'
      });
    });
  }

  function bindEvents() {
    root.querySelectorAll('[data-mode]').forEach((button) => {
      button.addEventListener('click', () => openMode(button.getAttribute('data-mode')));
    });

    const back = root.querySelector('[data-action="back"]');
    if (back) {
      back.addEventListener('click', () => {
        if (state.view === 'tailoring') {
          syncTailoringDraftFromDom();
          setState({ view: 'results', error: '', busy: false });
          return;
        }

        setState({ view: 'landing', error: '', busy: false });
      });
    }

    root.querySelectorAll('[data-suggestion]').forEach((button) => {
      button.addEventListener('click', () => {
        if (state.view === 'atelier' && state.mode === 'conversation') {
          sendMessage(button.getAttribute('data-suggestion'));
        } else {
          const value = button.getAttribute('data-suggestion');
          const textarea = root.querySelector('[data-note]');
          if (textarea) {
            textarea.value = value;
            state.note = value;
            state.brief = value;
          }
        }
      });
    });

    const form = root.querySelector('[data-chat-form]');
    if (form) {
      form.addEventListener('submit', (event) => {
        event.preventDefault();
        const input = root.querySelector('[data-chat-input]');
        if (!input) {
          return;
        }

        const value = input.value;
        input.value = '';
        sendMessage(value);
      });
    }

    const fileInput = root.querySelector('[data-file-input]');
    if (fileInput) {
      fileInput.addEventListener('change', () => {
        const file = fileInput.files && fileInput.files[0];
        if (!file) {
          return;
        }

        setState({ busy: true, error: '' });
        uploadFile(file).then((data) => {
          setState({
            busy: false,
            attachmentId: data.attachment_id || 0,
            attachmentUrl: data.url || '',
            readyForConcepts: true
          });
        }).catch((error) => {
          setState({ busy: false, error: error.message || 'Upload failed.' });
        });
      });
    }

    const note = root.querySelector('[data-note]');
    if (note) {
      note.addEventListener('input', () => {
        state.note = note.value;
        state.brief = note.value;
      });
    }

    root.querySelectorAll('[data-action="generate"]').forEach((button) => {
      button.addEventListener('click', () => generateConcepts());
    });

    root.querySelectorAll('[data-action="restart"]').forEach((button) => {
      button.addEventListener('click', () => openMode(state.mode));
    });

    root.querySelectorAll('[data-action="select-concept"]').forEach((button) => {
      button.addEventListener('click', () => {
        const index = Number(button.getAttribute('data-index'));
        if (!Number.isNaN(index)) {
          openTailoring(index);
        }
      });
    });

    const tailoringPhoto = root.querySelector('#ba_customization_photo');
    if (tailoringPhoto) {
      tailoringPhoto.addEventListener('change', () => {
        const file = tailoringPhoto.files && tailoringPhoto.files[0];
        if (file) {
          uploadTailoringPhoto(file);
        }
      });
    }

    const tailoringSubmit = root.querySelector('[data-action="submit-tailoring"]');
    if (tailoringSubmit) {
      tailoringSubmit.addEventListener('click', () => submitTailoredSelection());
    }

    initTailoringStage();
  }

  function renderLanding() {
    root.innerHTML = `
      <section class="ba-shell">
        <header class="ba-header">
          <span class="ba-brand">Bespoke <span>Atelier</span></span>
          <span class="ba-kicker">AI Couture Studio</span>
        </header>
        <section class="ba-hero">
          <p class="ba-eyebrow">Begin your gown</p>
          <h1>Three ways into your <em>bespoke</em> design</h1>
          <p class="ba-lead">Choose how the conversation begins. Each path leads to the same place - a gown that exists nowhere else.</p>
        </section>
        <section class="ba-card-grid">
          <button class="ba-card ba-card-conversation" data-mode="conversation">
            <span class="ba-card-index">I</span>
            <div class="ba-card-copy">
              <p class="ba-eyebrow">Speak with our AI Stylist</p>
              <h2>Through Conversation</h2>
              <p>A guided dialogue. She asks the questions a master tailor would, then creates dress images automatically when the brief is complete.</p>
              <span class="ba-link">Enter -></span>
            </div>
          </button>
          <button class="ba-card ba-card-reference" data-mode="reference">
            <span class="ba-card-index">II</span>
            <div class="ba-card-copy">
              <p class="ba-eyebrow">Upload a gown you love</p>
              <h2>From a Reference</h2>
              <p>A designer silhouette, a magazine clipping, an heirloom. We reinterpret it into something entirely yours.</p>
              <span class="ba-link">Enter -></span>
            </div>
          </button>
          <button class="ba-card ba-card-sketch" data-mode="sketch">
            <span class="ba-card-index">III</span>
            <div class="ba-card-copy">
              <p class="ba-eyebrow">Refine an idea you have</p>
              <h2>From a Sketch</h2>
              <p>A pencil sketch, mood-board, or collage becomes a polished couture rendering.</p>
              <span class="ba-link">Enter -></span>
            </div>
          </button>
        </section>
      </section>
    `;
  }

  function renderAtelier() {
    const copy = modeCopy(state.mode);
    const messages = state.history.map((item) => `
      <article class="ba-message ba-message-${escapeHtml(item.role)}">
        <div class="ba-message-label">${item.role === 'assistant' ? 'The Stylist' : 'You'}</div>
        <p>${escapeHtml(item.content)}</p>
      </article>
    `).join('');

    const uploadPane = state.mode === 'conversation' ? '' : `
      <section class="ba-upload-section">
        <label class="ba-upload">
          ${state.attachmentUrl ? `<img src="${escapeHtml(state.attachmentUrl)}" alt="Inspiration" class="ba-preview" />` : '<span class="ba-upload-plus">+</span>'}
          <span class="ba-upload-title">${state.attachmentUrl ? 'Inspiration uploaded' : 'Choose an image'}</span>
          <span class="ba-upload-meta">JPG - PNG - WebP - up to 15MB</span>
          <input type="file" accept="image/*" data-file-input />
        </label>
        <textarea class="ba-note" data-note placeholder="${escapeHtml(copy.placeholder)}">${escapeHtml(state.note)}</textarea>
        <div class="ba-suggestion-row">
          <button type="button" data-suggestion="Keep the romance, soften the structure.">Keep the romance</button>
          <button type="button" data-suggestion="Preserve the silhouette, modernize the fabric and finish.">Modernize the finish</button>
          <button type="button" data-suggestion="Translate this into something lighter and more fluid.">Make it more fluid</button>
        </div>
      </section>
    `;

    const conversationPane = state.mode !== 'conversation' ? '' : `
      <section class="ba-chat">
        <div class="ba-message-list">${messages}</div>
        <div class="ba-suggestion-row">
          ${state.suggestions.map((item) => `<button type="button" data-suggestion="${escapeHtml(item)}">${escapeHtml(item)}</button>`).join('')}
        </div>
        <form class="ba-chat-form" data-chat-form>
          <input type="text" data-chat-input placeholder="Share what comes to mind..." />
          <button type="submit"${state.busy ? ' disabled' : ''}>Send -></button>
        </form>
      </section>
    `;

    root.innerHTML = `
      <section class="ba-shell">
        <header class="ba-header">
          <span class="ba-brand">Bespoke <span>Atelier</span></span>
          <button class="ba-back" data-action="back">< Atelier</button>
        </header>
        <section class="ba-hero ba-hero-small">
          <p class="ba-eyebrow">${escapeHtml(copy.eyebrow)}</p>
          <h1>${escapeHtml(copy.title)}</h1>
          <div class="ba-divider"><span></span><i>◇</i><span></span></div>
          ${copy.description ? `<p class="ba-lead ba-lead-narrow">${escapeHtml(copy.description)}</p>` : ''}
        </section>
        ${uploadPane}
        ${conversationPane}
        ${state.error ? `<p class="ba-error">${escapeHtml(state.error)}</p>` : ''}
        <div class="ba-actions">
          <button type="button" class="ba-primary" data-action="generate"${state.busy ? ' disabled' : ''}>${state.busy ? 'Creating dress images...' : 'Create dress images'}</button>
        </div>
      </section>
    `;
  }

  function renderResults() {
    const cards = state.concepts.map((concept, index) => `
      <article class="ba-result-card${state.selectedConceptIndex === index ? ' ba-result-card-selected' : ''}">
        ${concept.image_url
          ? `<img src="${escapeHtml(concept.image_url)}" alt="${escapeHtml(concept.title || 'Concept render')}" class="ba-result-image" />`
          : `<div class="ba-result-image ba-result-image-placeholder">${escapeHtml(concept.error || 'Creating dress image...')}</div>`}
        <div class="ba-result-copy">
          <p class="ba-eyebrow">${escapeHtml(concept.tagline || 'Atelier concept')}</p>
          <h2>${escapeHtml(concept.title || 'Untitled concept')}</h2>
          <p>${escapeHtml(concept.error ? `${concept.summary} ${concept.error}` : concept.summary || '')}</p>
          <button
            type="button"
            class="ba-select-button"
            data-action="select-concept"
            data-index="${index}"
            ${!concept.image_url || state.busy ? ' disabled' : ''}
          >Select this dress and tailor it here</button>
        </div>
      </article>
    `).join('');

    root.innerHTML = `
      <section class="ba-shell">
        <header class="ba-header">
          <span class="ba-brand">Bespoke <span>Atelier</span></span>
          <button class="ba-back" data-action="back">< Atelier</button>
        </header>
        <section class="ba-hero ba-hero-small">
          <p class="ba-eyebrow">Your concepts</p>
          <h1>Three couture directions</h1>
          <p class="ba-lead ba-lead-narrow">${escapeHtml(state.brief)}</p>
          ${state.renderingImages ? '<p class="ba-lead ba-lead-narrow">Creating dress images with Nano Banana...</p>' : ''}
        </section>
        <section class="ba-results">${cards}</section>
        ${state.error ? `<p class="ba-error">${escapeHtml(state.error)}</p>` : ''}
        <div class="ba-actions">
          <button type="button" class="ba-primary" data-action="restart">Refine this path</button>
        </div>
      </section>
    `;
  }

  function renderTailoring() {
    const concept = getSelectedConcept();

    if (!concept) {
      setState({ view: 'results', error: 'Select a concept before continuing.' });
      return;
    }

    root.innerHTML = `
      <section class="ba-shell ba-tailoring-stage" data-ba-tailoring-stage>
        <header class="ba-header">
          <span class="ba-brand">Bespoke <span>Atelier</span></span>
          <button class="ba-back" data-action="back">< Concepts</button>
        </header>
        <section class="ba-tailoring-summary">
          <div class="ba-tailoring-summary__image-wrap">
            <img src="${escapeHtml(concept.image_url || '')}" alt="${escapeHtml(concept.title || 'Selected concept')}" class="ba-tailoring-summary__image" />
          </div>
          <div class="ba-tailoring-summary__copy">
            <p class="ba-eyebrow">${escapeHtml(concept.tagline || 'Selected concept')}</p>
            <h1>${escapeHtml(concept.title || 'Tailor this dress')}</h1>
            <p class="ba-lead ba-lead-narrow">${escapeHtml(concept.summary || state.brief)}</p>
            <p class="ba-tailoring-summary__brief">${escapeHtml(state.brief)}</p>
            ${state.tailoringPhotoUrl ? `<p class="ba-tailoring-summary__upload">Customization photo uploaded: <a href="${escapeHtml(state.tailoringPhotoUrl)}" target="_blank" rel="noopener">${escapeHtml(state.tailoringPhotoName || 'View file')}</a></p>` : ''}
          </div>
        </section>
        <div class="ba-tailoring-stage__markup">
          ${config.tailoringMarkup || ''}
        </div>
        <div class="ba-tailoring-hidden-inputs" data-tailoring-hidden-inputs></div>
        ${state.error ? `<p class="ba-error">${escapeHtml(state.error)}</p>` : ''}
        <div class="ba-actions">
          <button type="button" class="ba-primary" data-action="submit-tailoring"${state.busy ? ' disabled' : ''}>${state.busy ? escapeHtml(config.messages?.addingToCart || 'Adding your tailored dress to cart...') : 'Add to cart and continue to checkout'}</button>
        </div>
      </section>
    `;
  }

  function render() {
    if (state.view === 'landing') {
      renderLanding();
    } else if (state.view === 'results') {
      renderResults();
    } else if (state.view === 'tailoring') {
      renderTailoring();
    } else {
      renderAtelier();
    }

    bindEvents();
  }

  render();
})();

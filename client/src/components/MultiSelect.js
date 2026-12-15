import React, { useState, useRef, useEffect } from 'react';
import i18n from 'i18n';
import Icon from './Icon';
import useDomId from '../lib/domId';

/**
 * Compact, searchable multi-select. Collapsed it shows the chosen items as
 * removable chips plus a search box; focusing/typing reveals a filtered,
 * scrollable option list beneath it.
 *
 * Two modes:
 *  - Static: pass `options` (id => label). Filtering happens client-side. Use
 *    for small, bounded lists (e.g. groups).
 *  - Async: pass `onSearch(term) => Promise<[{id, name}]>`. Options are fetched
 *    on demand (debounced) so large lists (e.g. users on a big site) never load
 *    up front. Pass `labels` (id => name) so already-selected items still show
 *    their names as chips.
 *
 * Fully React-controlled (unlike a native <select multiple>, which the CMS
 * auto-enhances and desyncs from React state).
 *
 * Pass `inputId` so an external <FieldLabel htmlFor> can label the search box.
 */
export default function MultiSelect({ options, value, onChange, placeholder, onSearch, labels, inputId }) {
  const isAsync = typeof onSearch === 'function';
  const selected = (value || []).map(String);
  const [query, setQuery] = useState('');
  const [open, setOpen] = useState(false);
  const [results, setResults] = useState([]);
  const [loading, setLoading] = useState(false);
  // Async label cache: seeded from `labels`, augmented by search results, so
  // chips always show a name even for ids not in the current results.
  const [labelCache, setLabelCache] = useState({});
  const ref = useRef(null);
  const timer = useRef(null);
  const optionIdBase = useDomId('wf-ms');

  useEffect(() => {
    const onDocMouseDown = (e) => {
      if (ref.current && !ref.current.contains(e.target)) {
        setOpen(false);
      }
    };
    document.addEventListener('mousedown', onDocMouseDown);
    return () => document.removeEventListener('mousedown', onDocMouseDown);
  }, []);

  // Seed the label cache from the labels prop (keeping any learned labels).
  useEffect(() => {
    if (labels) {
      setLabelCache((cache) => ({ ...labels, ...cache }));
    }
  }, [labels]);

  // Debounced async search whenever the dropdown is open and the query changes.
  useEffect(() => {
    if (!isAsync || !open) {
      return undefined;
    }
    clearTimeout(timer.current);
    setLoading(true);
    timer.current = setTimeout(() => {
      Promise.resolve(onSearch(query.trim()))
        .then((res) => {
          const list = Array.isArray(res) ? res : [];
          setResults(list);
          setLabelCache((cache) => {
            const next = { ...cache };
            list.forEach((o) => { next[String(o.id)] = o.name; });
            return next;
          });
        })
        .catch(() => setResults([]))
        .finally(() => setLoading(false));
    }, 250);
    return () => clearTimeout(timer.current);
  }, [query, open, isAsync, onSearch]);

  if (!isAsync && Object.keys(options || {}).length === 0) {
    return (
      <p className="wf-builder__field-help">{i18n._t('WorkflowBuilder.NO_OPTIONS', 'No options available.')}</p>
    );
  }

  const labelFor = (id) => {
    if (isAsync) {
      return labelCache[String(id)] !== undefined ? labelCache[String(id)] : id;
    }
    return options[id] !== undefined ? options[id] : id;
  };

  const emit = (ids) => onChange(ids.map((v) => parseInt(v, 10)));
  const toggle = (id) => {
    const set = new Set(selected);
    if (set.has(String(id))) { set.delete(String(id)); } else { set.add(String(id)); }
    emit(Array.from(set));
    // A pick completes the search, so the box is ready for the next one.
    setQuery('');
  };
  const remove = (id) => emit(selected.filter((s) => s !== String(id)));

  const q = query.trim().toLowerCase();
  const menuOptions = isAsync
    ? results.map((o) => [String(o.id), o.name])
    : Object.entries(options).filter(([, name]) => !q || String(name).toLowerCase().includes(q));

  return (
    <div className={`wf-ms ${open ? 'wf-ms--open' : ''}`} ref={ref}>
      <div className="wf-ms__control" onClick={() => setOpen(true)} role="presentation">
        {selected.length === 0 && !query && <span className="wf-ms__placeholder">{i18n._t('WorkflowBuilder.NONE_SELECTED', 'None selected')}</span>}
        {selected.map((id) => (
          <span className="wf-ms__chip" key={id}>
            {labelFor(id)}
            <button
              type="button"
              className="wf-ms__chip-remove"
              onClick={(e) => { e.stopPropagation(); remove(id); }}
              aria-label={i18n.inject(i18n._t('WorkflowBuilder.REMOVE_OPTION', 'Remove {label}'), { label: labelFor(id) })}
            >
              <Icon name="cross" />
            </button>
          </span>
        ))}
        <input
          id={inputId}
          className="wf-ms__input"
          type="text"
          value={query}
          onChange={(e) => { setQuery(e.target.value); setOpen(true); }}
          onFocus={() => setOpen(true)}
          placeholder={selected.length === 0
            ? (placeholder || i18n._t('WorkflowBuilder.SEARCH', 'Search…'))
            : i18n._t('WorkflowBuilder.ADD_MORE', 'Add more…')}
        />
      </div>

      {open && (
        <div className="wf-ms__menu">
          {loading && <div className="wf-ms__empty">{i18n._t('WorkflowBuilder.SEARCHING', 'Searching…')}</div>}
          {!loading && menuOptions.length === 0 && (
            <div className="wf-ms__empty">
              {isAsync && q === ''
                ? i18n._t('WorkflowBuilder.TYPE_TO_SEARCH', 'Type to search')
                : i18n._t('WorkflowBuilder.NO_MATCHES', 'No matches')}
            </div>
          )}
          {!loading && menuOptions.map(([id, name]) => (
            <label className="wf-ms__option" key={id} htmlFor={`${optionIdBase}-${id}`}>
              <input
                id={`${optionIdBase}-${id}`}
                type="checkbox"
                checked={selected.includes(String(id))}
                onChange={() => toggle(id)}
              />
              <span>{name}</span>
            </label>
          ))}
        </div>
      )}
    </div>
  );
}

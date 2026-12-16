import React, { useState, useRef, useEffect } from 'react';
import i18n from 'i18n';
import Icon from './Icon';
import useDomId from '../lib/domId';

const SEARCH_DELAY_MS = 250;

const KEY = Object.freeze({
  DOWN: 'ArrowDown',
  UP: 'ArrowUp',
  ENTER: 'Enter',
  ESCAPE: 'Escape',
  BACKSPACE: 'Backspace',
});

/**
 * Searches as the query changes while the menu is open, debounced. Results
 * also teach the label cache, so chips keep their names.
 */
const useAsyncSearch = ({ onSearch, open, query, isAsync, setLabelCache }) => {
  const [results, setResults] = useState([]);
  const [loading, setLoading] = useState(false);
  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    if (!isAsync || !open) {
      return undefined;
    }
    setLoading(true);
    // Only the latest search may answer: a slower, earlier one is ignored.
    let current = true;
    const timer = setTimeout(() => {
      Promise.resolve(onSearch(query.trim()))
        .then((res) => {
          if (!current) return;
          const list = Array.isArray(res) ? res : [];
          setResults(list);
          setFailed(false);
          setLabelCache((cache) => list.reduce((next, o) => ({ ...next, [String(o.id)]: o.name }), cache));
        })
        .catch(() => {
          if (!current) return;
          setResults([]);
          setFailed(true);
        })
        .finally(() => {
          if (current) setLoading(false);
        });
    }, SEARCH_DELAY_MS);

    return () => {
      current = false;
      clearTimeout(timer);
    };
  }, [query, open, isAsync, onSearch, attempt, setLabelCache]);

  return {
    results, loading, failed, retry: () => setAttempt((n) => n + 1),
  };
};

/**
 * What the menu says when it has no options to show, which is also announced.
 */
const menuMessage = ({
  loading, failed, count, isAsync, query,
}) => {
  if (loading) return i18n._t('WorkflowBuilder.SEARCHING', 'Searching…');
  if (failed) return i18n._t('WorkflowBuilder.SEARCH_FAILED', 'The search failed.');
  if (count > 0) {
    return i18n.inject(i18n._t('WorkflowBuilder.RESULT_COUNT', '{count} results available.'), { count });
  }
  return isAsync && query === ''
    ? i18n._t('WorkflowBuilder.TYPE_TO_SEARCH', 'Type to search')
    : i18n._t('WorkflowBuilder.NO_MATCHES', 'No matches');
};

/**
 * Searchable multi-select following the ARIA combobox pattern: the search box
 * keeps focus while Arrow keys move through the options, Enter picks or
 * unpicks one, and Escape or leaving the field closes the menu. The chosen
 * items show as removable chips, and the menu's state is announced.
 *
 * Two modes:
 *  - Static: pass `options` (id => label), filtered in the browser. For small,
 *    bounded lists such as groups.
 *  - Async: pass `onSearch(term) => Promise<[{id, name}]>`; a rejected promise
 *    shows an error with a retry. Pass `labels` (id => name) so items already
 *    chosen show their names.
 *
 * Pass `inputId` so an external <FieldLabel htmlFor> labels the search box.
 */
export default function MultiSelect({
  options, value, onChange, placeholder, onSearch, labels, inputId,
}) {
  const isAsync = typeof onSearch === 'function';
  const selected = (value || []).map(String);
  const [query, setQuery] = useState('');
  const [open, setOpen] = useState(false);
  const [activeIndex, setActiveIndex] = useState(-1);
  const [labelCache, setLabelCache] = useState({});
  const rootRef = useRef(null);
  const inputRef = useRef(null);
  const idBase = useDomId('wf-ms');
  const listId = `${idBase}-list`;
  const search = useAsyncSearch({
    onSearch, open, query, isAsync, setLabelCache,
  });

  useEffect(() => {
    if (labels) {
      setLabelCache((cache) => ({ ...labels, ...cache }));
    }
  }, [labels]);

  const q = query.trim().toLowerCase();
  const menuOptions = isAsync
    ? search.results.map((o) => [String(o.id), o.name])
    : Object.entries(options || {}).filter(([, name]) => !q || String(name).toLowerCase().includes(q));

  useEffect(() => {
    setActiveIndex(-1);
  }, [query, open, menuOptions.length]);

  if (!isAsync && Object.keys(options || {}).length === 0) {
    return (
      <p className="wf-builder__field-help">{i18n._t('WorkflowBuilder.NO_OPTIONS', 'No options available.')}</p>
    );
  }

  const labelFor = (id) => {
    const source = isAsync ? labelCache : options;
    return source[String(id)] !== undefined ? source[String(id)] : id;
  };

  const emit = (ids) => onChange(ids.map((v) => parseInt(v, 10)));
  const toggle = (id) => {
    const set = new Set(selected);
    if (set.has(String(id))) {
      set.delete(String(id));
    } else {
      set.add(String(id));
    }
    emit(Array.from(set));
    setQuery('');
  };
  const remove = (id) => {
    emit(selected.filter((s) => s !== String(id)));
    inputRef.current?.focus();
  };

  const optionId = (index) => `${idBase}-option-${index}`;
  const showOptions = !search.loading && !search.failed && menuOptions.length > 0;

  const moveActive = (step) => {
    // Opening a closed menu with an arrow key lands on its first option.
    if (!open) {
      setOpen(true);
      setActiveIndex(0);
      return;
    }
    if (menuOptions.length === 0) return;
    setActiveIndex((index) => (index + step + menuOptions.length) % menuOptions.length);
  };

  const handleKeyDown = (event) => {
    if (event.key === KEY.DOWN || event.key === KEY.UP) {
      event.preventDefault();
      moveActive(event.key === KEY.DOWN ? 1 : -1);
    } else if (event.key === KEY.ENTER) {
      // Enter must never submit the CMS edit form from here.
      event.preventDefault();
      if (open && showOptions && activeIndex >= 0 && activeIndex < menuOptions.length) {
        toggle(menuOptions[activeIndex][0]);
      }
    } else if (event.key === KEY.ESCAPE && open) {
      event.preventDefault();
      event.stopPropagation();
      setOpen(false);
    } else if (event.key === KEY.BACKSPACE && query === '' && selected.length > 0) {
      remove(selected[selected.length - 1]);
    }
  };

  const handleBlur = (event) => {
    if (!rootRef.current || !rootRef.current.contains(event.relatedTarget)) {
      setOpen(false);
    }
  };

  const message = menuMessage({
    loading: search.loading, failed: search.failed, count: menuOptions.length, isAsync, query: q,
  });

  return (
    <div className={`wf-ms ${open ? 'wf-ms--open' : ''}`} ref={rootRef} onBlur={handleBlur}>
      <div className="wf-ms__control" onClick={() => inputRef.current?.focus()} role="presentation">
        {selected.length === 0 && !query && (
          <span className="wf-ms__placeholder">{i18n._t('WorkflowBuilder.NONE_SELECTED', 'None selected')}</span>
        )}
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
          ref={inputRef}
          id={inputId}
          className="wf-ms__input"
          type="text"
          role="combobox"
          aria-expanded={open}
          aria-controls={listId}
          aria-autocomplete="list"
          aria-activedescendant={open && showOptions && activeIndex >= 0 && activeIndex < menuOptions.length ? optionId(activeIndex) : undefined}
          autoComplete="off"
          value={query}
          onChange={(e) => { setQuery(e.target.value); setOpen(true); }}
          onFocus={() => setOpen(true)}
          onKeyDown={handleKeyDown}
          placeholder={selected.length === 0
            ? (placeholder || i18n._t('WorkflowBuilder.SEARCH', 'Search…'))
            : i18n._t('WorkflowBuilder.ADD_MORE', 'Add more…')}
        />
      </div>

      <div className="wf-ms__status" role="status" aria-live="polite">{open ? message : ''}</div>

      <div className="wf-ms__menu" hidden={!open}>
        <ul className="wf-ms__list" id={listId} role="listbox" aria-multiselectable="true" hidden={!showOptions}>
          {showOptions && menuOptions.map(([id, name], index) => {
            const isSelected = selected.includes(String(id));
            return (
              <li
                key={id}
                id={optionId(index)}
                role="option"
                aria-selected={isSelected}
                className={`wf-ms__option ${index === activeIndex ? 'wf-ms__option--active' : ''}`}
                // Picking with the mouse keeps focus in the search box.
                onMouseDown={(e) => e.preventDefault()}
                onClick={() => toggle(id)}
              >
                <span className={`wf-ms__check ${isSelected ? 'wf-ms__check--on' : ''}`} aria-hidden="true">
                  {isSelected && <Icon name="check" />}
                </span>
                <span className="wf-ms__option-label">{name}</span>
              </li>
            );
          })}
        </ul>
        {!showOptions && (
          <div className="wf-ms__empty">
            <span>{message}</span>
            {search.failed && (
              <button
                type="button"
                className="wf-ms__retry"
                onMouseDown={(e) => e.preventDefault()}
                onClick={search.retry}
              >
                {i18n._t('WorkflowBuilder.TRY_AGAIN', 'Try again')}
              </button>
            )}
          </div>
        )}
      </div>
    </div>
  );
}

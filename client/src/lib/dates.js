import i18n from 'i18n';

// The server sends ISO 8601 dates with a time zone. A database-style
// "Y-m-d H:i:s" value is read too: browsers only parse it with a "T" in it.
const toDate = (dateStr) => new Date(String(dateStr).replace(' ', 'T'));

// Dates follow the browser's locale.
const DATE_LOCALE = undefined;

export const formatRelativeDate = (dateStr) => {
  if (!dateStr) return '';

  const date = toDate(dateStr);
  const now = new Date();
  const diffMs = now - date;
  const diffSecs = Math.floor(diffMs / 1000);
  const diffMins = Math.floor(diffSecs / 60);
  const diffHours = Math.floor(diffMins / 60);
  const diffDays = Math.floor(diffHours / 24);

  if (diffSecs < 60) return i18n._t('WorkflowPanel.JUST_NOW', 'Just now');
  if (diffMins < 60) return i18n.inject(i18n._t('WorkflowPanel.MINUTES_AGO', '{count}m ago'), { count: diffMins });
  if (diffHours < 24) return i18n.inject(i18n._t('WorkflowPanel.HOURS_AGO', '{count}h ago'), { count: diffHours });
  if (diffDays < 7) return i18n.inject(i18n._t('WorkflowPanel.DAYS_AGO', '{count}d ago'), { count: diffDays });

  return date.toLocaleDateString(DATE_LOCALE, {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
  });
};

export const formatFullDate = (dateStr) => {
  if (!dateStr) return '';

  const date = toDate(dateStr);

  return date.toLocaleDateString(DATE_LOCALE, {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
};

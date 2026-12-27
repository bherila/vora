import { useId, useState } from 'react';
import { toast } from 'sonner';

import { fetchWrapper } from '@/fetchWrapper';
import { pageLocale, t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/** Every language in App\Support\Locales, by its <html lang> code and its own name. */
export const LANGUAGES = [
  { code: 'en', name: 'English' },
  { code: 'es', name: 'Español' },
  { code: 'fr', name: 'Français' },
  { code: 'zh-Hans', name: '简体中文' },
  { code: 'zh-Hant', name: '繁體中文' },
] as const;

interface LanguagePickerProps {
  /** Hide the label's text where the control explains itself, as in the footer. */
  compact?: boolean;
  /** Shows the page again in the new language; injected in tests. */
  reload?: () => void;
}

/** Changes the site's language, for this browser and the signed-in account. */
export function LanguagePicker({ compact = false, reload = () => window.location.reload() }: LanguagePickerProps) {
  const id = useId();
  const [saving, setSaving] = useState(false);

  const choose = async (code: string): Promise<void> => {
    setSaving(true);
    try {
      await fetchWrapper.post('/api/locale', { locale: code.replace('-', '_') });
      reload();
    } catch (error) {
      setSaving(false);
      toast.error(typeof error === 'string' ? error : t('Could not change the language.'));
    }
  };

  return (
    <span className={cn(compact ? 'inline-flex items-center' : 'grid gap-1')}>
      <label htmlFor={id} className={compact ? 'sr-only' : 'text-sm font-medium'}>{t('Language')}</label>
      <select
        id={id}
        value={pageLocale()}
        disabled={saving}
        onChange={(event) => void choose(event.target.value)}
        className={cn('rounded-md border border-input bg-background px-2 text-sm text-foreground', compact ? 'h-8' : 'h-10 w-full max-w-xs')}
      >
        {LANGUAGES.map(({ code, name }) => <option key={code} value={code} lang={code}>{name}</option>)}
      </select>
    </span>
  );
}

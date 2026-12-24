import { useState } from 'react';

import { Checkbox } from '@/components/ui/checkbox';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';

interface MediaSettings {
  explore_show_uploader: boolean;
}

interface MediaSettingsResponse {
  data?: Partial<MediaSettings>;
}

/**
 * The instance-wide Explore display switch. Its current value arrives with
 * the page, so the review list's own requests are not affected.
 */
export function ExploreSettingsCard() {
  const [showUploader, setShowUploader] = useState<boolean>(
    () => readInitialData<{ media_settings?: Partial<MediaSettings> }>().media_settings?.explore_show_uploader === true,
  );
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const save = async (next: boolean): Promise<void> => {
    setSaving(true);
    setError('');
    try {
      const response = await fetchWrapper.put('/api/admin/media/settings', { explore_show_uploader: next }) as MediaSettingsResponse;
      setShowUploader(response.data?.explore_show_uploader ?? next);
    } catch (err) {
      setError(typeof err === 'string' ? err : t('The Explore setting could not be saved.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <section aria-labelledby="explore-settings-heading" className="mb-6 rounded-md border p-4">
      <h2 id="explore-settings-heading" className="text-base font-semibold">{t('Explore')}</h2>
      <label className="mt-2 flex items-start gap-2 text-sm">
        <Checkbox
          className="mt-0.5"
          checked={showUploader}
          disabled={saving}
          onCheckedChange={(checked) => void save(checked === true)}
        />
        <span>
          {tx('Show who shared each item on Explore media cards<span>Applies to everyone. Media shared as a persona shows only the persona\'s name.</span>', { span: (text) => <span className="block text-xs text-muted-foreground">{text}</span> })}
        </span>
      </label>
      {error && <p role="alert" className="mt-2 text-sm text-destructive">{error}</p>}
    </section>
  );
}

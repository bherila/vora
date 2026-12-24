import { useState } from 'react';

import { Avatar } from '@/components/avatar';
import { switchActiveIdentity, useIdentityStore } from '@/identity';
import { t } from '@/lib/i18n';

interface UploadIdentityChipsProps {
  disabled?: boolean;
}

/**
 * "Post as" for the upload page. Picking a chip switches the navbar's
 * "Creating as" identity, so there is only ever one authoring choice; the
 * uploader follows it. Absent for accounts without personas.
 */
export function UploadIdentityChips({ disabled = false }: UploadIdentityChipsProps) {
  const { identities, activeIdentityId } = useIdentityStore();
  const [switching, setSwitching] = useState(false);
  const [error, setError] = useState('');

  if (identities.length < 2) return null;

  const pick = async (id: number | null): Promise<void> => {
    setSwitching(true);
    setError('');
    try {
      await switchActiveIdentity(id);
    } catch {
      setError(t('Could not switch who you are posting as. Try again.'));
    } finally {
      setSwitching(false);
    }
  };

  return (
    <div className="grid gap-2">
      <span id="upload-post-as" className="text-sm font-medium">{t('Post as')}</span>
      <div role="group" aria-labelledby="upload-post-as" className="flex flex-wrap gap-2">
        {identities.map((identity) => {
          const active = identity.id === activeIdentityId;
          return (
            <button
              key={identity.id ?? 'account'}
              type="button"
              aria-pressed={active}
              disabled={disabled || switching}
              onClick={() => void pick(identity.id)}
              className={`flex min-h-11 items-center gap-2 rounded-full border py-1 pl-1 pr-3 text-sm focus-visible:outline-2 focus-visible:outline-ring disabled:opacity-60 ${active ? 'border-foreground bg-muted font-medium' : 'border-border bg-background hover:bg-muted'}`}
            >
              <Avatar name={identity.displayName} src={identity.avatarUrl} crop={identity.avatarCrop} sizeClassName="h-8 w-8" />
              {identity.displayName}
            </button>
          );
        })}
      </div>
      <p className="text-xs text-muted-foreground">{t('Picking one also switches “Creating as” in the navbar.')}</p>
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    </div>
  );
}

import { useEffect, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';

export interface MediaTag {
  id: number;
  slug: string;
  name: string;
  promoted: boolean;
}

export const tagCatalog = '/api/admin/media-tags';

export function useTagCatalog() {
  const [tags, setTags] = useState<MediaTag[]>([]);
  const [error, setError] = useState('');
  useEffect(() => {
    let active = true;
    void fetchWrapper.get(tagCatalog).then((result: { data: MediaTag[] }) => {
      if (active) setTags(result.data);
    }).catch(() => { if (active) setError(t('Could not load media tags. Close and try again.')); });
    return () => { active = false; };
  }, []);
  return { tags, setTags, error, setError };
}

interface TagBadgesProps { tags: MediaTag[] | undefined }

export function TagBadges({ tags }: TagBadgesProps) {
  if (!tags?.length) return null;
  return <span className="flex flex-wrap gap-1">{tags.map((tag) =>
    <Badge key={tag.id} variant={tag.slug === 'official' ? 'default' : 'secondary'} className="max-w-full whitespace-normal break-all">{tag.name}</Badge>,
  )}</span>;
}

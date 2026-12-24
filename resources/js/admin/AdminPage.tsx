import { PageHeader } from 'bwh-ui';
import type { ReactNode } from 'react';

interface AdminPageProps {
  title: string;
  description?: ReactNode;
  /** Buttons or links for the whole page. */
  actions?: ReactNode;
  /** Forms and settings read best at `reading` width; lists and grids use the space there is. */
  width?: 'reading' | 'browsing';
  children: ReactNode;
}

/** The heading and width that every page in the admin layout shares. The layout adds the padding. */
export function AdminPage({ title, description, actions, width = 'browsing', children }: AdminPageProps) {
  return (
    <div className={`w-full space-y-6 ${width === 'reading' ? 'max-w-3xl' : 'max-w-7xl'}`}>
      <PageHeader title={title} description={description} actions={actions} className="[&_.ui-page-description]:max-w-3xl" />
      {children}
    </div>
  );
}

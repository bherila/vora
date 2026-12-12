import type { ComponentProps, MouseEvent } from 'react';
import { useRef, useState } from 'react';

import { cn } from '@/lib/utils';
import { escapeUrlMetacharacters, safeInternalUrl } from '@/security/dom-url';

interface ProtectedImageProps extends ComponentProps<'img'> {
  /** The authorized application asset route, used once if storage expires. */
  fallbackSrc?: string | null | undefined;
}

export function ProtectedImage({ className, onContextMenu, src, fallbackSrc, onError, ...props }: ProtectedImageProps) {
  const primary = src ? escapeUrlMetacharacters(src) : undefined;
  const fallback = safeInternalUrl(fallbackSrc);
  const key = `${src ?? ''}\0${fallback ?? ''}`;
  const attempted = useRef<string | null>(null);
  const [failed, setFailed] = useState<string | null>(null);

  const preventImageMenu = (event: MouseEvent<HTMLImageElement>): void => {
    event.preventDefault();
    onContextMenu?.(event);
  };

  return (
    <img
      {...props}
      src={failed === key && fallback ? fallback : primary}
      onError={(event) => {
        if (src && fallback && fallback !== src && attempted.current !== key) {
          attempted.current = key;
          setFailed(key);
          return;
        }
        onError?.(event);
      }}
      draggable={false}
      onContextMenu={preventImageMenu}
      className={cn('select-none', className)}
    />
  );
}

import { type ChangeEvent, type DragEvent, useId, useRef, useState } from 'react';

import { Button } from '@/components/ui/button';
import { t, tc } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { droppedFolders, type FolderSelection, pickedFolder } from '@/media/folderSelection';

interface FileDropzoneProps {
  accept: string;
  disabled?: boolean;
  files: File[];
  label: string;
  multiple?: boolean;
  onFilesChange: (files: File[]) => void;
  onFolders?: (selection: Promise<FolderSelection>) => void;
  helperText?: string;
  browseLabel?: string;
}

function formatFileList(files: File[]): string {
  if (files.length === 0) {
    return t('No files selected.');
  }

  const firstFile = files[0];
  if (files.length === 1 && firstFile) {
    return firstFile.name;
  }

  return tc(':count files selected.', files.length);
}

function filesFromList(fileList: FileList | null, multiple: boolean): File[] {
  const files = Array.from(fileList ?? []);

  return multiple ? files : files.slice(0, 1);
}

export function FileDropzone({ accept, disabled = false, files, label, multiple = false, onFilesChange, onFolders, helperText, browseLabel = t('Browse files') }: FileDropzoneProps) {
  const inputId = useId();
  const inputRef = useRef<HTMLInputElement>(null);
  const folderRef = useRef<HTMLInputElement>(null);
  const [dragActive, setDragActive] = useState(false);

  const openPicker = (): void => {
    if (!disabled) {
      inputRef.current?.click();
    }
  };

  const handleChange = (event: ChangeEvent<HTMLInputElement>): void => {
    onFilesChange(filesFromList(event.target.files, multiple));
    event.target.value = '';
  };

  const handleDragOver = (event: DragEvent<HTMLButtonElement>): void => {
    event.preventDefault();
    if (!disabled) {
      setDragActive(true);
    }
  };

  const handleDrop = (event: DragEvent<HTMLButtonElement>): void => {
    event.preventDefault();
    setDragActive(false);
    if (!disabled) {
      const folders = onFolders && droppedFolders(event.dataTransfer);
      if (folders) onFolders(folders);
      else onFilesChange(filesFromList(event.dataTransfer.files, multiple));
    }
  };

  return (
    <div className="grid min-w-0 grid-cols-1 gap-2">
      <input
        ref={inputRef}
        id={inputId}
        type="file"
        accept={accept}
        multiple={multiple}
        disabled={disabled}
        onChange={handleChange}
        className="sr-only"
      />
      <button
        type="button"
        aria-describedby={`${inputId}-selected`}
        disabled={disabled}
        onClick={openPicker}
        onDragEnter={handleDragOver}
        onDragOver={handleDragOver}
        onDragLeave={() => setDragActive(false)}
        onDrop={handleDrop}
        className={cn(
          'rounded-lg border border-dashed border-border bg-muted/30 px-4 py-8 text-center transition hover:border-primary hover:bg-muted/50 focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px] disabled:pointer-events-none disabled:opacity-50',
          dragActive && 'border-primary bg-muted/60',
        )}
      >
        <span className="block font-medium">{label}</span>
        <span className="mt-1 block text-sm text-muted-foreground">{helperText ?? t('Drag and drop here, or click to browse.')}</span>
        <span className="mt-4 inline-flex h-8 items-center justify-center rounded-md border bg-background px-3 text-sm font-medium shadow-xs">
          {browseLabel}
        </span>
      </button>
      {onFolders && 'webkitdirectory' in HTMLInputElement.prototype && <>
        <input
          type="file"
          hidden
          multiple
          disabled={disabled}
          ref={(input) => {
            folderRef.current = input;
            if (input) input.webkitdirectory = true;
          }}
          onChange={(event) => {
            const selected = Array.from(event.target.files ?? []);
            event.target.value = '';
            if (selected.length) onFolders(Promise.resolve(pickedFolder(selected)));
          }}
        />
        <Button type="button" variant="outline" className="justify-self-center" disabled={disabled} onClick={() => folderRef.current?.click()}>
          {t('Browse folders')}
        </Button>
      </>}
      <p id={`${inputId}-selected`} className="break-words text-sm text-muted-foreground">
        {formatFileList(files)}
      </p>
    </div>
  );
}

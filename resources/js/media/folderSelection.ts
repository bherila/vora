// Keep local paths out of File.name, upload titles and server requests.
export interface FolderSelection {
  files: File[];
  paths: Map<File, string>;
  skipped: number;
  unreadable: number;
}

// Match the upload formats in config/media.php. Directory entries sometimes
// have no MIME type, notably for HEIC and QuickTime originals.
const types = new Map(Object.entries({
  jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp',
  gif: 'image/gif', avif: 'image/avif', heic: 'image/heic', heif: 'image/heif',
  mp4: 'video/mp4', mov: 'video/quicktime', webm: 'video/webm', mkv: 'video/x-matroska',
}));
const supported = new Set(types.values());

function addFile(selection: FolderSelection, file: File, path: string): void {
  if (!file.type || file.type === 'application/octet-stream') {
    const type = types.get(file.name.split('.').pop()?.toLowerCase() ?? '');
    if (type) file = new File([file], file.name, { type, lastModified: file.lastModified });
  }
  if (!supported.has(file.type) || file.size === 0 || path.split('/').some((part) => part.startsWith('.'))) {
    selection.skipped++;
    return;
  }
  selection.files.push(file);
  selection.paths.set(file, path);
}

export function pickedFolder(files: File[]): FolderSelection {
  const selection: FolderSelection = { files: [], paths: new Map(), skipped: 0, unreadable: 0 };
  for (const file of files) addFile(selection, file, file.webkitRelativePath || file.name);
  return selection;
}

async function visit(entry: FileSystemEntry, parent: string, selection: FolderSelection): Promise<void> {
  const path = parent + entry.name;
  try {
    if (entry.isFile) {
      const file = await new Promise<File>((resolve, reject) => (entry as FileSystemFileEntry).file(resolve, reject));
      addFile(selection, file, path);
    } else if (entry.isDirectory) {
      const reader = (entry as FileSystemDirectoryEntry).createReader();
      // Chromium returns at most 100 entries per call. Only an empty batch ends the directory.
      for (;;) {
        const children = await new Promise<FileSystemEntry[]>((resolve, reject) => reader.readEntries(resolve, reject));
        if (!children.length) break;
        for (const child of children) await visit(child, path + '/', selection);
      }
    }
  } catch {
    selection.unreadable++;
  }
}

/** Capture every entry synchronously. The drag data store closes when drop returns. */
export function droppedFolders(transfer: DataTransfer): Promise<FolderSelection> | null {
  const roots = Array.from(transfer.items ?? []).filter((item) => item.kind === 'file')
    .map((item) => item.webkitGetAsEntry?.() ?? item.getAsFile());
  if (!roots.some((root) => root && 'isDirectory' in root && root.isDirectory)) return null;

  return readRoots(roots);
}

async function readRoots(roots: (FileSystemEntry | File | null)[]): Promise<FolderSelection> {
  const selection = pickedFolder([]);
  for (const root of roots) {
    if (!root) selection.unreadable++;
    else if ('isDirectory' in root) await visit(root, '', selection);
    else addFile(selection, root, root.name);
  }
  return selection;
}

import { folderSourcePath } from './folderSelection';

test('a folder path is sent in NFC and a loose file has none', () => {
  expect(folderSourcePath('Trip/Day 1/IMG_0001.jpg')).toBe('Trip/Day 1/IMG_0001.jpg');
  expect(folderSourcePath('Cafe\u0301/IMG_0001.jpg')).toBe('Caf\u00e9/IMG_0001.jpg');
  expect(folderSourcePath('IMG_0001.jpg')).toBeNull();
});

test('a path the server would refuse is left out rather than failing the upload', () => {
  expect(folderSourcePath(Array.from({ length: 32 }, () => 'a').join('/'))).not.toBeNull();
  expect(folderSourcePath(Array.from({ length: 33 }, () => 'a').join('/'))).toBeNull();
  expect(folderSourcePath(`${'a'.repeat(1018)}/b.jpg`)).not.toBeNull();
  expect(folderSourcePath(`${'a'.repeat(1019)}/b.jpg`)).toBeNull();
  for (const path of ['/Trip/a.jpg', 'Trip/../a.jpg', 'Trip/./a.jpg', 'Trip//a.jpg', 'Trip/', 'Trip\\a/b.jpg', 'Trip/a\u0007.jpg', 'Trip/a\u0085.jpg']) {
    expect(folderSourcePath(path)).toBeNull();
  }
});

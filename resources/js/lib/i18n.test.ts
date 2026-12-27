import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

import { formatList, formatLocale, formatNumber, t, tc } from '@/lib/i18n';
import { tx, txc } from '@/lib/i18n-rich';

function speak(lang: string, messages: Record<string, string> = {}): void {
  document.documentElement.lang = lang;
  window.voraMessages = messages;
}

afterEach(() => {
  document.documentElement.lang = '';
  delete window.voraMessages;
  jest.restoreAllMocks();
});

describe('t', () => {
  it('returns the English sentence when there is no translation', () => {
    expect(t('Save')).toBe('Save');
    speak('es', { Cancel: 'Cancelar' });
    expect([t('Save'), t('Cancel')]).toEqual(['Save', 'Cancelar']);
  });

  it('fills placeholders, once, and leaves unknown ones alone', () => {
    speak('fr', { ':name joined :place': ':place : :name est là' });
    expect(t(':name joined :place', { name: ':place', place: 'Lyon' })).toBe('Lyon : :place est là');
    expect(t('At 10:30 for :who, :missing', { who: null })).toBe('At 10:30 for , :missing');
  });
});

describe('tc', () => {
  const key = ':count photo|:count photos';

  it('chooses the form of the language, not of English', () => {
    expect([0, 1, 2].map((count) => tc(key, count))).toEqual(['0 photos', '1 photo', '2 photos']);
    speak('fr', { [key]: ':count image|:count images' });
    expect([0, 1, 2].map((count) => tc(key, count))).toEqual(['0 image', '1 image', '2 images']);
    speak('zh-Hans', { [key]: ':count 张照片' });
    expect([0, 1, 2].map((count) => tc(key, count))).toEqual(['0 张照片', '1 张照片', '2 张照片']);
  });

  it('writes the number for the reader unless the caller gives its text', () => {
    speak('es', { [key]: ':count foto|:count fotos' });
    expect(tc(key, 12345)).toBe('12.345 fotos');
    expect(tc(key, 1, { count: '1+' })).toBe('1+ foto');
  });
});

describe('formats', () => {
  it('keeps the browser’s region when it is the same language', () => {
    const language = jest.spyOn(navigator, 'language', 'get');
    language.mockReturnValue('en-GB');
    speak('en');
    expect(formatLocale()).toBe('en-GB');
    speak('fr');
    expect(formatLocale()).toBe('fr');
    language.mockReturnValue('zh-TW');
    speak('zh-Hans');
    expect(formatLocale()).toBe('zh-Hans');
  });

  it('joins names and writes numbers as the language does', () => {
    speak('es');
    expect(formatList(['Ana', 'Iris'])).toBe('Ana e Iris');
    speak('zh-Hant');
    expect(formatList(['甲', '乙', '丙'])).toBe('甲、乙和丙');
    speak('fr');
    expect(formatNumber(12345.6)).toBe('12\u202f345,6');
  });
});

describe('tx', () => {
  const html = (node: React.ReactNode): string => renderToStaticMarkup(createElement('p', null, node));

  it('puts elements where the translation has them', () => {
    speak('es', { 'Read <a>the :name guide</a> first.': 'Antes, <a>lee la guía de :name</a>.' });
    const node = tx('Read <a>the :name guide</a> first.', { a: (text) => createElement('a', { href: '/x' }, text), name: createElement('b', null, 'Ana') });
    expect(html(node)).toBe('<p>Antes, <a href="/x">lee la guía de <b>Ana</b></a>.</p>');
  });

  it('never reads a value or a translation as HTML', () => {
    speak('es', { 'Hi :name': 'Hola <i>:name' });
    expect(html(tx('Hi :name', { name: '<img>' }))).toBe('<p>Hola &lt;i&gt;&lt;img&gt;</p>');
  });

  it('chooses the form for a number', () => {
    expect(html(txc('<b>:count</b> photo|<b>:count</b> photos', 2, { b: (text) => createElement('b', null, text) }))).toBe('<p><b>2</b> photos</p>');
  });
});

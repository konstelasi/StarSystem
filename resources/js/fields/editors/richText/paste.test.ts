// @vitest-environment page
import { expect, test } from 'vite-plus/test';
import { linkAddress } from '@/fields/editors/richText/address';
import { checkHtml } from '@/fields/editors/richText/html';
import {
    cleanPastedHtml,
    hasLocalPicture,
} from '@/fields/editors/richText/paste';

const pasted = (html: string) => checkHtml(cleanPastedHtml(html)).output;

test('Google Docs keeps its emphasis and loses the bold wrapper', () => {
    expect(
        pasted(
            '<meta charset="utf-8"><b style="font-weight:normal;" id="docs-internal-guid-1"><h2 dir="ltr"><span style="font-size:16pt;font-weight:700">Title</span></h2><p dir="ltr" style="line-height:1.38"><span style="color:#000;font-weight:400">Plain </span><span style="font-weight:700">bold</span><span style="font-style:italic"> it</span></p><br><p><a href="https://x.test"><span style="text-decoration:underline">link</span></a></p></b>',
        ),
    ).toBe(
        '<h2>Title</h2><p>Plain <strong>bold</strong><em> it</em></p><p><a href="https://x.test">link</a></p>',
    );
});

test('a nested Google Docs list stays nested', () => {
    expect(
        pasted(
            '<ul><li dir="ltr" aria-level="1"><p role="presentation"><span>a</span></p></li><ul><li aria-level="2"><p><span>b</span></p></li></ul><li><p>c</p></li></ul>',
        ),
    ).toBe('<ul><li>a<ul><li>b</li></ul></li><li>c</li></ul>');
});

test('Word paragraphs with typed bullets become lists', () => {
    const item = (level: number, marker: string, text: string) =>
        `<p class=MsoListParagraph style='text-indent:-18.0pt;mso-list:l0 level${level} lfo1'><![if !supportLists]><span style='font-family:Symbol'><span style='mso-list:Ignore'>${marker}<span style='font:7.0pt "Times New Roman"'>&nbsp;&nbsp; </span></span></span><![endif]>${text}<o:p></o:p></p>`;

    expect(
        pasted(
            `<html xmlns:o="urn:schemas-microsoft-com:office:office"><head><style>p{margin:0}</style></head><body><!--StartFragment--><p class=MsoNormal><b>Hi</b><o:p></o:p></p><p class=MsoNormal><o:p>&nbsp;</o:p></p>${item(1, '·', 'one')}${item(2, 'o', 'deeper')}${item(1, '·', 'two')}<p class=MsoNormal>Then</p>${item(1, '1.', 'first')}${item(1, '2.', 'second')}<!--EndFragment--></body></html>`,
        ),
    ).toBe(
        '<p><strong>Hi</strong></p><ul><li>one<ul><li>deeper</li></ul></li><li>two</li></ul><p>Then</p><ol><li>first</li><li>second</li></ol>',
    );
});

test('a picture that is only on the clipboard is left out and noticed', () => {
    const html =
        '<p>a<img src="file:///C:/a.png"><img src="/files/1/b.png"></p>';

    expect(hasLocalPicture(html)).toBe(true);
    expect(hasLocalPicture('<img src="https://x.test/a.png">')).toBe(false);
    expect(pasted(html)).toBe('<p>a<img src="/files/1/b.png"></p>');
});

test('a copy from the editor itself is left alone', () => {
    const html = '<p data-pm-slice="1 1 []"><b>a</b></p>';

    expect(cleanPastedHtml(html)).toBe(html);
});

test('a typed address becomes one a browser can follow', () => {
    expect(linkAddress(' example.com/a ')).toBe('https://example.com/a');
    expect(linkAddress('ibu@warung.test')).toBe('mailto:ibu@warung.test');
    expect(linkAddress('/about')).toBe('/about');
    expect(linkAddress('#menu')).toBe('#menu');
    expect(linkAddress('tel:+6221')).toBe('tel:+6221');
    expect(linkAddress('javascript:alert(1)')).toBeNull();
    expect(linkAddress('java\tscript:alert(1)')).toBeNull();
    expect(linkAddress('two words')).toBeNull();
    expect(linkAddress('word')).toBeNull();
    expect(linkAddress('')).toBeNull();
});

// @vitest-environment page
import { expect, test } from 'vite-plus/test';
import { checkHtml } from '@/fields/editors/richText/html';

test.each([
    ['nothing', ''],
    ['plain words', 'Just words & more'],
    ['paragraphs', '<p>One</p>\n<p>Two  <em>words</em> </p>'],
    ['older spellings', '<p><b>Bold</b> <i>it</i> <strike>x</strike></p>'],
    ['marks in another order', '<p><em><strong>x</strong></em>y</p>'],
    ['every heading', '<h1>a</h1><h2>b</h2><h3>c</h3><h6>f</h6>'],
    ['a tight list', '<ul><li>a</li><li>b<ul><li>c</li></ul></li></ul>'],
    ['a loose list', '<ol start="3"><li><p>a</p></li><li><p>b</p></li></ol>'],
    ['a quote without a paragraph', '<blockquote>q</blockquote>'],
    ['code', '<pre><code class="language-php">a &lt; b\n  c</code></pre>'],
    ['preformatted text', '<pre>a\n  b</pre>'],
    ['a line break', '<p>a<br>\nb</p>'],
    ['a line', '<p>a</p><hr><p>b</p>'],
    ['small letters', '<p>H<sub>2</sub>O, m<sup>2</sup></p>'],
    ['code in a link', '<p><a href="/x"><code>f()</code></a></p>'],
    [
        'what the cleaner adds',
        '<p><a href="https://x.test/?a&#61;1" title="T" rel="noopener">l</a><img src="/files/1/a.png" alt="1.50" width="10" loading="lazy" /></p>',
    ],
    [
        'a captioned picture',
        '<figure><a href="/b"><img src="/a.png" alt=""></a><figcaption>A <em>cap</em></figcaption></figure>',
    ],
    ['a picture on its own', '<img src="/a.png" alt="A">'],
    [
        'a table',
        '<table><thead><tr><th scope="col">H</th><th>I</th></tr></thead><tbody><tr><td>a</td><td>b</td></tr></tbody></table>',
    ],
    [
        'a table with its headings in the body',
        '<table><tbody><tr><th>H</th></tr><tr><td>a</td></tr></tbody></table>',
    ],
    [
        'a wide cell',
        '<figure><table><tr><td colspan="2">a</td></tr><tr><td>b</td><td>c</td></tr></table></figure>',
    ],
    ['a hard space', '<p>a&nbsp;b</p><p>&nbsp;</p>'],
])('%s opens formatted', (_, html) => {
    const checked = checkHtml(html);

    expect(checked.lost).toEqual([]);
    expect(checked.same).toBe(true);
    // What comes out has to open formatted too, and stay as it is.
    expect(checkHtml(checked.output)).toMatchObject({
        same: true,
        output: checked.output,
    });
});

test.each([
    ['a comment', '<p>a</p><!--more--><p>b</p>', 'hidden comments'],
    ['a comment in a line', '<p>a<!-- x -->b</p>', 'hidden comments'],
    ['a class', '<p class="lead">a</p>', 'style classes'],
    [
        'a class on a list item',
        '<ul><li class="x">a</li></ul>',
        'style classes',
    ],
    [
        'a style',
        '<p style="color:red">a</p>',
        'colours, sizes and other styles',
    ],
    ['an anchor', '<p><a id="top"></a>a</p>', 'names that links can point to'],
    [
        'an embed',
        '<p>a</p><iframe src="https://v.test"></iframe>',
        'embedded frames, such as videos',
    ],
    ['a script', '<p>a</p><script>x()</script>', 'scripts'],
    ['a style sheet at the top', '<style>p{}</style><p>a</p>', 'style sheets'],
    ['a wrapper', '<div><p>a</p></div>', 'the <div> tag'],
    ['a marked word', '<p>a <mark>b</mark></p>', 'the <mark> tag'],
    [
        'a table caption',
        '<table><caption>c</caption><tbody><tr><td>a</td></tr></tbody></table>',
        'table captions',
    ],
    [
        'a table footer',
        '<table><tbody><tr><td>a</td></tr></tbody><tfoot><tr><td>f</td></tr></tfoot></table>',
        'table footers',
    ],
    [
        'a stored picture',
        '<p><img src="data:image/png;base64,AA"></p>',
        'pictures',
    ],
    ['a script link', '<p><a href="javascript:x()">a</a></p>', 'links'],
    [
        'a counted item',
        '<ol><li value="4">a</li></ol>',
        'the "value" attribute',
    ],
    [
        'a whole page',
        '<body class="x"><p>a</p></body>',
        'the page around the text',
    ],
    ['bold in code', '<pre>a <b>b</b></pre>', 'the <strong> tag'],
    ['a video', '<video src="/a.mp4"></video>', 'videos'],
])('%s opens as source', (_, html, lost) => {
    const checked = checkHtml(html);

    expect(checked.same).toBe(false);
    expect(checked.lost).toContain(lost);
});

test('an uneven table opens as source, since the editor would add cells', () => {
    expect(
        checkHtml(
            '<table><tr><td>a</td><td>b</td></tr><tr><td>c</td></tr></table>',
        ).same,
    ).toBe(false);
});

test('lists, cells and headings come out the way people write them', () => {
    expect(
        checkHtml(
            '<ul><li><p>a</p></li></ul><table><tr><th>H</th></tr><tr><td><p>c</p></td></tr></table><p></p>',
        ).output,
    ).toBe(
        '<ul><li>a</li></ul><table><thead><tr><th>H</th></tr></thead><tbody><tr><td>c</td></tr></tbody></table>',
    );
});

test('a heading that reaches into the body stays out of the thead', () => {
    const html =
        '<table><tbody><tr><th rowspan="2">H</th><th>I</th></tr><tr><td>c</td></tr></tbody></table>';

    expect(checkHtml(html)).toMatchObject({ same: true, output: html });
});

test('a long list of losses is cut short', () => {
    const { lost } = checkHtml(
        '<!--a--><div class="a" id="b" style="top:0"><video></video><svg></svg></div>',
    );

    expect(lost).toHaveLength(5);
    expect(lost.at(-1)).toBe('other markup');
});

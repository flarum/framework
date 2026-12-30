import hasParentSegment from '../../../../src/common/utils/hasParentSegment';

describe('hasParentSegment', () => {
  it.each([
    '/api/tags/..',
    '/api/tags/../../assets/file',
    'https://forum.test/api/tags/../../assets/file?include=children',
    '../assets/file',
    '/api/tags/..%2F..%2Fassets%2Ffile',
    '/api/tags/..%2f..%2fassets%2ffile',
    '/api/tags/%2e%2E/assets/file',
    '/api/tags/.%2e/assets/file',
    '/api/tags/..\\..\\assets\\file',
    '/api/tags/..%5C..%5Cassets%5Cfile',
    '/api/tags/..%252F..%252Fassets%252Ffile',
    '/api/tags/%252e%252e%252fassets',
    '/api/tags/..%25%32%66..%25%32%66assets',
    '/api/tags/a%5Cb%2F..%2F..%2Fassets',
    '/api/tags/.\t./.\n./assets/file',
    '/api/tags/..\x01',
    '/api/tags/..%3Finclude',
    '/api/tags/a%2F..%2Fb',
    '/api/tags/.. ',
    '/api/tags/..?include=children',
    '/api/tags/..#fragment',
  ])('finds one in %j', (url) => {
    expect(hasParentSegment(url)).toBe(true);
  });

  it.each([
    '/api/tags',
    '/api/tags/general?include=children,children.parent',
    'https://forum.test/api/discussions/1-hello...world',
    '/api/tags/c%23%3F',
    '/api/tags/..hidden',
    '/api/tags/wait..',
    '/api/tags/...',
    '/api/tags/a%2Fb',
    '/api/tags/100%',
    '/api/users/%E6%97%A5%E6%9C%AC',
    '/api/discussions?filter[q]=../../etc',
    '/api/discussions?filter%5Bq%5D=..%2F..%2Fetc',
  ])('leaves %j alone', (url) => {
    expect(hasParentSegment(url)).toBe(false);
  });

  it('copes with any depth of encoding', () => {
    expect(hasParentSegment('/api/tags/..%' + '25'.repeat(20000) + '2Fassets')).toBe(true);
  });
});

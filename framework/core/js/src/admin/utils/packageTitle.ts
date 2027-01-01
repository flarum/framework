import app from '../app';

export default function packageTitle(name: string): string {
  if (name === 'flarum/core') return 'Flarum';

  return Object.values(app.data.extensions).find((extension) => extension.name === name)?.extra['flarum-extension'].title ?? name;
}

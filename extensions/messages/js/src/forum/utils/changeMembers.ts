import app from 'flarum/forum/app';
import type Group from 'flarum/common/models/Group';
import type User from 'flarum/common/models/User';
import type Dialog from '../../common/models/Dialog';

export default function changeMembers(dialog: Dialog, change: 'add' | 'remove', users: User[], groups: Group[] = []): Promise<Dialog> {
  return app
    .request<any>({
      method: 'POST',
      url: `${app.forum.attribute('apiUrl')}/dialogs/${dialog.id()}/${change}-members`,
      body: {
        data: {
          attributes: {
            users: users.map((user) => ({ id: user.id() })),
            groups: groups.map((group) => ({ id: group.id() })),
          },
        },
      },
    })
    .then((payload) => {
      app.store.pushPayload(payload);

      return dialog;
    });
}

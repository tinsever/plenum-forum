# Account switcher

A separate plugin (`com.tinsever.wcf.accountSwitcher`) in this repository. It
works with or without the forum.

Users link their accounts and switch between them from the user panel without
logging in again. Links are transitive: linking A with B and B with C lets A
reach C. Changing the password of an account removes its links. Accounts with
multi-factor authentication ask for it before the switch. The check mark in the
menu marks the notifications of all other linked accounts as read. The counters
next to an account switch to it and open its unread items.

Users can sort their accounts and mark one as the main account. They can also
create a new account that is linked immediately, without confirming its email
address. This is not available if registration is disabled or needs approval.

With the forum installed, users can reply and start threads with a linked
account without switching. The permissions, limits and spam checks of that
account apply. Accounts with multi-factor authentication cannot be used.

- Settings: Configuration > Options > Users > Account Switcher. Unread items,
  "Write as", new accounts, the main account and sorting can each be turned off.
- Permissions: "Can use the account switcher" and "Can create linked accounts" in the
  user group options

Install `com.tinsever.wcf.accountSwitcher.tar` from the package server or the
[releases](https://github.com/tinsever/plenum-forum/releases).

## Upgrading from Forum 1.0.0 Beta 2 or older

Up to Beta 2 the account switcher was part of the forum package. Beta 3 removed
it, so install the plugin to keep it. The plugin takes over the existing links
on installation, in either order. Its settings and group permissions are taken
over as well if the plugin is installed before the forum is updated.

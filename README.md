# AdvancedUserManager
**The user management your site was missing.** AdvancedUserManager finds, sorts, exports and cleans the users of your Evolution CMS site, even thousands at a time. One zip for 1.4, 3.1 Community Edition and 3.5 (PHP 7.4+, MySQL or MariaDB).

**more info and instructions:** https://www.tattoocms.it/extras/modules/advancedusermanager.html

## Features
- **Find the users you need**: filters by registration date, last login, group, role, status, ID, text and email domain, with wildcards such as `example.com *.xyz *casino*`.
- **Conditions on any field**: is, is not, contains, starts with, one of, greater, less, empty... picked from menus, on standard fields, 3.x user TVs and WebLoginPE fields.
- **Your own list**: choose the columns to show, 3.x user TVs and WebLoginPE fields included, and sort by any of them with a click. Every manager keeps their own choice.
- **Say goodbye to old spammers**: every email domain with its number of users and how many never logged in. Pick the bad ones and delete their users together.
- **Change groups in bulk**: add users to a group, move them, or take them out.
- **Export to CSV**: the whole list, the filtered one or the selected users, with the columns you choose. One option keeps only the users fit for a newsletter.
- **Advanced export**: a dedicated tab to build your own lists, with every field of your users, 3.x user TVs and WebLoginPE fields included (VAT number, address, interests...). Choose the columns, their order and titles, sort by any field, keep only the users with a certain field, check the preview, and save it all as a template that every manager can reuse.
- **Export to PDF**: a clean table with the same columns, ready to read, print or archive.
- **Backup and restore**: the users are saved before the deletion, and come back with one click.
- **Evolution 3.x user TVs friendly**: finds, shows and exports the values of the user TVs, each with its own caption and category, like in the user profile. In the advanced export they are columns and conditions, and backup, deletion and restore include them too.
- **WebLoginPE friendly**: finds, shows, exports and deletes the data in `web_user_attributes_extended` too.
- **Managers are safe**: managers can be listed too, with a padlock, but never changed or deleted. On 3.x the module tells them from the web users by their role.
- **Read-only access**: assign the module to a manager group, and its members can search and export even without permissions on the users. They cannot change anything.
- **Speaks 8 languages**: English, Italian, German, Spanish, French, Dutch, Russian and Ukrainian.

Install the zip with **Extras**.

## 1.1.0
- Advanced export: sort by any field, 3.x user TVs and WebLoginPE fields included. The templates save the sort order too.
- Search with conditions on any field: is, is not, contains, starts with, one of, greater, less, empty... All of them or at least one must match. The advanced export has the same ones.
- Exports: choose the name of the file. In the advanced export it starts from the name of the template.
- User list: choose the columns to show and their order, and sort by any of them.
- User list templates: save columns, order and search with a name, and switch from one list to another. Every manager can use them.
- Templates are safe: a copy is made before every change, and the Backups tab brings back the missing ones.
- Download and upload the templates, to keep them or to take them to another site: groups, roles and fields are matched by name.
- Sorting ignores the spaces and invisible characters before a value, and reads accented letters saved as entities by WebLoginPE.
- Evolution 3.x: the user TVs are grouped by category, in the same order as in the user profile, in the user details and in the lists of fields.
- Dark theme: fixed the corner of the first tab and the table headings.

## 1.0.1
- Same spacing and font sizes as MakeExtras.
- Fixed the browser console warnings about form fields without a label.

## 1.0.0
- First release.

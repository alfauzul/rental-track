-- update-91-side-menu (24 Dec 2026): each person orders their own side menu and hides items they do not use (zul).
-- Run once in phpMyAdmin on the rentaltrack database. Safe: adds one column, no data changed.
-- Empty (NULL) means the default menu, which Admin sets in Settings > Side menu.
ALTER TABLE staff ADD COLUMN side_menu TEXT NULL AFTER home_favourites;

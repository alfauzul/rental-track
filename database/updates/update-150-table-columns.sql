-- update-150-table-columns (29 Dec 2026): each person picks the columns they see in the Fleet list (zul).
-- Run once in phpMyAdmin on the rentaltrack database. Safe: adds one column, no data changed.
-- Empty (NULL) means the standard columns of the person's role.
ALTER TABLE staff ADD COLUMN table_columns TEXT NULL AFTER side_menu;

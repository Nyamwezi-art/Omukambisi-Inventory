# Omukambisi Inventory Management System

A PHP and MySQL application for managing inventory, sales, purchases, suppliers, deliveries, and related operations.

## Stack

- PHP
- MySQL
- HTML, CSS, JavaScript

## Local setup

1. Place the project folder in your local PHP server's web root.
2. Create a MySQL database and update the connection settings in `config/config.php` for your own machine.
3. Import `config/schema.sql` then apply the migration scripts in `config/` as needed.
4. Open the application through your local web server.

Local database records and backup files are excluded from this repository copy.
### First local administrator

If the `users` table is empty, double-click `tools/database/create-first-admin.cmd` and choose your own username and password in the terminal. The tool runs only from CLI, refuses to run once an account exists, and does not modify the login code. Never share your password in chat or commit it.

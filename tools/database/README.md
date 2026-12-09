# Local database controls

- Start the shared, isolated MySQL server: 	ools/database/start-mysql.cmd
- Create this project's separate database: 	ools/database/create-database.cmd
- Stop the shared server: 	ools/database/stop-mysql.cmd

Database: `omukambisi_isms` on 127.0.0.1:3308, user oot with no password. The data lives in C:\xampp\mysql\data_ezra, separate from the existing XAMPP data folder.

The repository schema is imported into this local database.

The six PHP projects use separate databases on one local MySQL server. Keep the server running while switching between projects; stopping it affects all six local databases.

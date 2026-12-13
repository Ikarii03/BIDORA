# BIDORA – Online Auction System

BIDORA is a web-based online auction platform developed using PHP and MySQL/MariaDB. It allows users to participate in auctions, place bids, manage listings, and purchase items through an organized auction system.

## Features

### Buyer Features
- User registration and login
- Browse available auction listings
- Search and explore item categories
- Place bids on active auctions
- View bidding history
- View won auctions
- Manage delivery addresses
- Manage account preferences
- Checkout and track orders
- Switch between Buyer Mode and Seller Mode (for approved sellers)

### Seller Features
- Apply for seller privileges
- Create and manage auction listings
- Upload item images
- Monitor active and completed auctions
- View auction results
- Manage customer orders
- Update order statuses
- Switch between Seller Mode and Buyer Mode

### Administrator Features
- Administrator dashboard
- Manage registered users
- Review seller applications
- Approve or reject seller applications
- Manage auction listings
- Cancel active auctions
- View auction results

## Technologies Used

- PHP
- MySQL / MariaDB
- HTML5
- CSS3
- JavaScript
- Bootstrap (if applicable)
- XAMPP
- phpMyAdmin
- Git and GitHub

## Requirements

Before running BIDORA, install:

- XAMPP
- PHP
- MySQL or MariaDB
- A modern web browser

## Installation

1. Install and open XAMPP.
2. Start Apache and MySQL.
3. Place the BIDORA project folder inside XAMPP's `htdocs` directory.
4. Open phpMyAdmin at `http://localhost/phpmyadmin`.
5. Create a database named `bidora_db`.
6. Configure your local database connection in `config/db.php`.
7. Set up the database tables and relationships using the database setup SQL file when it is provided.
8. Open BIDORA in your browser:

   `http://localhost/BIDORA/`

## Database Configuration

BIDORA uses a MySQL/MariaDB database named `bidora_db`.

The local database configuration file is:

`config/db.php`

This file contains local database connection settings and should not be uploaded to GitHub because it may contain private credentials.

Use `config/db.example.php` as a reference when configuring your local connection.

## User Roles

BIDORA supports three account roles:

- **Administrator** – Manages the platform and seller applications.
- **Buyer** – Browses auctions and places bids.
- **Seller** – Creates auction listings and manages customer orders.

New registrations begin with Buyer access. Users can apply for Seller privileges, subject to administrator approval.

## Project Structure

```text
BIDORA/
│
├── admin/
│   ├── auction_results.php
│   ├── dashboard.php
│   ├── manage_items.php
│   └── manage_users.php
│
├── auth/
│   ├── login.php
│   ├── logout.php
│   └── register.php
│
├── config/
│   ├── auction.php
│   ├── db.example.php
│   └── db.php
│
├── uploads/
│
├── user/
│   ├── bidder_dashboard.php
│   ├── checkout.php
│   ├── create_item.php
│   ├── item_details.php
│   ├── marketplace.php
│   ├── my_bids.php
│   ├── my_items.php
│   ├── my_orders.php
│   ├── my_won_auctions.php
│   ├── preferences.php
│   ├── seller_dashboard.php
│   ├── seller_orders.php
│   ├── seller_results.php
│   └── settings.php
│
├── index.php
└── README.md
```

## Security

BIDORA includes security measures such as:

- Password hashing
- Prepared SQL statements
- Session management
- CSRF protection
- Input validation
- Image upload validation
- Database transactions for important operations

## Important Notes

- Never upload `config/db.php` or private database credentials.
- Do not upload database backups containing real user information.
- Payment methods are available in the checkout interface. Actual payment gateway integration requires a supported payment provider.
- The database setup SQL file will be provided separately from private database backups.

## Developer

**Project Name:** BIDORA – Online Auction System

**Purpose:** Academic Web Development Project

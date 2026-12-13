
CREATE DATABASE IF NOT EXISTS bidora_db
CHARACTER SET utf8mb4
COLLATE utf8mb4_general_ci;

USE bidora_db;

-- USERS
CREATE TABLE users (
    user_id INT(11) NOT NULL AUTO_INCREMENT,
    full_name VARCHAR(100) NOT NULL,
    username VARCHAR(50) NOT NULL,
    email VARCHAR(100) NOT NULL,
    password VARCHAR(255) NOT NULL,
    role ENUM('admin','seller','bidder') DEFAULT 'bidder',
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    first_name VARCHAR(50) DEFAULT NULL,
    middle_name VARCHAR(50) DEFAULT NULL,
    last_name VARCHAR(50) DEFAULT NULL,
    mobile_number VARCHAR(20) DEFAULT NULL,
    seller_status ENUM('not_applicable','not_applied','pending','approved','rejected') NOT NULL DEFAULT 'not_applied',
    preferences_completed TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id),
    UNIQUE KEY username (username),
    UNIQUE KEY email (email),
    KEY idx_users_seller_status (seller_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- CATEGORIES
CREATE TABLE categories (
    category_id INT(11) NOT NULL AUTO_INCREMENT,
    category_name VARCHAR(100) NOT NULL,
    icon_name VARCHAR(50) NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (category_id),
    UNIQUE KEY category_name (category_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- USER ADDRESSES
CREATE TABLE user_addresses (
    address_id INT(11) NOT NULL AUTO_INCREMENT,
    user_id INT(11) NOT NULL,
    recipient_name VARCHAR(150) NOT NULL,
    mobile_number VARCHAR(20) NOT NULL,
    region VARCHAR(100) NOT NULL,
    province VARCHAR(100) NOT NULL,
    city_municipality VARCHAR(100) NOT NULL,
    barangay VARCHAR(100) NOT NULL,
    street VARCHAR(150) NOT NULL,
    house_unit_number VARCHAR(100) DEFAULT NULL,
    postal_code VARCHAR(10) NOT NULL,
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (address_id),
    KEY idx_address_user (user_id),
    CONSTRAINT fk_address_user FOREIGN KEY (user_id)
        REFERENCES users (user_id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- USER CATEGORY PREFERENCES
CREATE TABLE user_category_preferences (
    preference_id INT(11) NOT NULL AUTO_INCREMENT,
    user_id INT(11) NOT NULL,
    category_id INT(11) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (preference_id),
    UNIQUE KEY unique_user_category (user_id, category_id),
    KEY idx_preference_category (category_id),
    CONSTRAINT fk_preference_user FOREIGN KEY (user_id)
        REFERENCES users (user_id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_preference_category FOREIGN KEY (category_id)
        REFERENCES categories (category_id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ITEMS
CREATE TABLE items (
    item_id INT(11) NOT NULL AUTO_INCREMENT,
    seller_id INT(11) NOT NULL,
    category_id INT(11) DEFAULT NULL,
    item_name VARCHAR(150) NOT NULL,
    description TEXT NOT NULL,
    image VARCHAR(255) DEFAULT NULL,
    starting_price DECIMAL(12,2) NOT NULL,
    current_price DECIMAL(12,2) NOT NULL,
    highest_bidder_id INT(11) DEFAULT NULL,
    end_date DATETIME NOT NULL,
    status ENUM('active','ended','cancelled') DEFAULT 'active',
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (item_id),
    KEY seller_id (seller_id),
    KEY highest_bidder_id (highest_bidder_id),
    KEY idx_items_category_id (category_id),
    CONSTRAINT fk_items_category FOREIGN KEY (category_id)
        REFERENCES categories (category_id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT items_ibfk_1 FOREIGN KEY (seller_id)
        REFERENCES users (user_id) ON UPDATE CASCADE,
    CONSTRAINT items_ibfk_2 FOREIGN KEY (highest_bidder_id)
        REFERENCES users (user_id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- BIDS
CREATE TABLE bids (
    bid_id INT(11) NOT NULL AUTO_INCREMENT,
    item_id INT(11) NOT NULL,
    bidder_id INT(11) NOT NULL,
    bid_amount DECIMAL(12,2) NOT NULL,
    bid_time TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (bid_id),
    KEY item_id (item_id),
    KEY bidder_id (bidder_id),
    CONSTRAINT bids_ibfk_1 FOREIGN KEY (item_id)
        REFERENCES items (item_id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT bids_ibfk_2 FOREIGN KEY (bidder_id)
        REFERENCES users (user_id) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- AUCTION RESULTS
CREATE TABLE auction_results (
    result_id INT(11) NOT NULL AUTO_INCREMENT,
    item_id INT(11) NOT NULL,
    winner_id INT(11) DEFAULT NULL,
    winning_amount DECIMAL(12,2) DEFAULT NULL,
    completed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (result_id),
    UNIQUE KEY item_id (item_id),
    KEY winner_id (winner_id),
    CONSTRAINT auction_results_ibfk_1 FOREIGN KEY (item_id)
        REFERENCES items (item_id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT auction_results_ibfk_2 FOREIGN KEY (winner_id)
        REFERENCES users (user_id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- SELLER APPLICATIONS
CREATE TABLE seller_applications (
    application_id INT(11) NOT NULL AUTO_INCREMENT,
    user_id INT(11) NOT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    admin_note TEXT DEFAULT NULL,
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME DEFAULT NULL,
    reviewed_by INT(11) DEFAULT NULL,
    PRIMARY KEY (application_id),
    KEY idx_application_user (user_id),
    KEY idx_application_status (status),
    KEY idx_application_reviewer (reviewed_by),
    CONSTRAINT fk_application_reviewer FOREIGN KEY (reviewed_by)
        REFERENCES users (user_id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_application_user FOREIGN KEY (user_id)
        REFERENCES users (user_id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ORDERS
CREATE TABLE orders (
    order_id INT(11) NOT NULL AUTO_INCREMENT,
    result_id INT(11) NOT NULL,
    buyer_id INT(11) NOT NULL,
    seller_id INT(11) NOT NULL,
    address_id INT(11) DEFAULT NULL,
    total_amount DECIMAL(12,2) NOT NULL,
    order_status ENUM('pending','confirmed','processing','shipped','delivered','cancelled') NOT NULL DEFAULT 'pending',
    recipient_name VARCHAR(150) NOT NULL,
    mobile_number VARCHAR(20) NOT NULL,
    region VARCHAR(100) NOT NULL,
    province VARCHAR(100) NOT NULL,
    city_municipality VARCHAR(100) NOT NULL,
    barangay VARCHAR(100) NOT NULL,
    street VARCHAR(150) NOT NULL,
    house_unit_number VARCHAR(100) DEFAULT NULL,
    postal_code VARCHAR(10) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (order_id),
    UNIQUE KEY unique_order_result (result_id),
    KEY idx_order_buyer (buyer_id),
    KEY idx_order_seller (seller_id),
    KEY idx_order_address (address_id),
    KEY idx_order_status (order_status),
    CONSTRAINT fk_order_address FOREIGN KEY (address_id)
        REFERENCES user_addresses (address_id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_order_buyer FOREIGN KEY (buyer_id)
        REFERENCES users (user_id) ON UPDATE CASCADE,
    CONSTRAINT fk_order_result FOREIGN KEY (result_id)
        REFERENCES auction_results (result_id) ON UPDATE CASCADE,
    CONSTRAINT fk_order_seller FOREIGN KEY (seller_id)
        REFERENCES users (user_id) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- PAYMENTS
CREATE TABLE payments (
    payment_id INT(11) NOT NULL AUTO_INCREMENT,
    order_id INT(11) NOT NULL,
    payment_method ENUM('cod','gcash','maya','card') NOT NULL,
    payment_status ENUM('pending','paid','failed','refunded','cancelled') NOT NULL DEFAULT 'pending',
    provider_reference VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (payment_id),
    UNIQUE KEY unique_payment_order (order_id),
    CONSTRAINT fk_payment_order FOREIGN KEY (order_id)
        REFERENCES orders (order_id) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ORDER STATUS HISTORY
CREATE TABLE order_status_history (
    history_id INT(11) NOT NULL AUTO_INCREMENT,
    order_id INT(11) NOT NULL,
    status ENUM('pending','confirmed','processing','shipped','delivered','cancelled') NOT NULL,
    note TEXT DEFAULT NULL,
    updated_by INT(11) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (history_id),
    KEY idx_history_order (order_id),
    KEY idx_history_user (updated_by),
    CONSTRAINT fk_history_order FOREIGN KEY (order_id)
        REFERENCES orders (order_id) ON UPDATE CASCADE,
    CONSTRAINT fk_history_user FOREIGN KEY (updated_by)
        REFERENCES users (user_id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- DEFAULT CATEGORIES
INSERT INTO categories (category_name, icon_name) VALUES
('Gadgets', 'smartphone'),
('Computers', 'laptop'),
('Clothing', 'shirt'),
('Shoes', 'footprints'),
('Watches', 'watch'),
('Jewelry', 'gem'),
('Arts & Crafts', 'palette'),
('Furniture', 'armchair'),
('Home & Living', 'house'),
('Gaming', 'gamepad-2'),
('Books', 'book-open'),
('Sports & Fitness', 'dumbbell'),
('Vehicles & Bikes', 'bike'),
('Musical Instruments', 'music'),
('Collectibles', 'trophy'),
('Automotive', 'car');

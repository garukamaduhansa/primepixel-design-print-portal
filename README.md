<div align="center">

# 🎨 PrimePixel
### Creative Graphic Design Studio & Digital Printing Web Application

[![PHP](https://img.shields.io/badge/PHP-8.x-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/)
[![MySQL](https://img.shields.io/badge/MySQL-PDO-4479A1?style=for-the-badge&logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Tailwind CSS](https://img.shields.io/badge/Tailwind_CSS-CDN-06B6D4?style=for-the-badge&logo=tailwindcss&logoColor=white)](https://tailwindcss.com/)
[![JavaScript](https://img.shields.io/badge/JavaScript-Vanilla_AJAX-F7DF1E?style=for-the-badge&logo=javascript&logoColor=black)](https://developer.mozilla.org/en-US/docs/Web/JavaScript)

**Instant sq.ft print quotations, service ordering with WhatsApp dispatch, real-time notifications, and a full Admin Control Center.**

<br/>

[![Live Demo](https://img.shields.io/badge/Live_Demo-primepixel.freedev.app-FF2E93?style=for-the-badge&logo=googlechrome&logoColor=white)](https://primepixel.freedev.app/)
[![GitHub Repo](https://img.shields.io/badge/GitHub-Repository-8B5CF6?style=for-the-badge&logo=github&logoColor=white)](https://github.com/garukamaduhansa/primepixel-design-print-portal)

</div>

---

## 🌐 Live Demo

* **Live Website:** [https://primepixel.freedev.app/](https://primepixel.freedev.app/)

---

## ✨ Key Features

### 🛍️ Customer Storefront & Ordering
- **Service Catalog & Category Filtering:** Browse creative design and printing services with instant category filtering.
- **Interactive Digital Printing Calculator:** Switch seamlessly between **Feet (`ft`)** and **Inches (`in`)**, choose **4-Pass (Normal)** or **6-Pass (High Quality)** rates, apply minimum charge rules, and calculate live totals by quantity.
- **Seamless Order Placement & WhatsApp Integration:** Saves orders directly to MySQL (`primepixel_db`) and generates a pre-filled WhatsApp order link for fast dispatch.
- **Customer Order Tracking & Notifications:** View order history (`Pending`, `In Progress`, `Completed`, `Cancelled`), delete orders when needed, receive completed-order popups/notifications, and change account passwords.
- **Special Inquiries ("Contact Us"):** Send questions or custom requests directly to the Admin Panel as special notifications.
- **Dark / Light Theme & Offer Popups:** Persistent Dark/Light mode toggle (`localStorage`) plus promotional offer popups.

### 🛡️ Admin Control Center
- **Multi-Filter Order Management:** Filter orders by customer, category/type, status, or keyword search (`#ID`, service, notes), update statuses, mark orders **Completed** in one click, or delete completed orders.
- **Drag-and-Drop Service Ordering:** Reorder service cards via drag-and-drop and persist the display order to the database.
- **Service, Banner & Hero Management:** Add, edit, and delete services, upload validated images (`JPG`, `PNG`, `WEBP` with MIME-type checks), reset custom banners to defaults, and update the main showcase banner.
- **Dynamic Printing Rates & Popups:** Update `4-Pass` rate, `6-Pass` rate, and `Minimum Charge` per sq.ft, and publish or toggle promotional popups.
- **Security, Users & Activity Monitor:** Update admin credentials, recover password using a security code, view registered users and recent activity logs, and perform a guarded (3-second countdown) system records reset.

---

## 🛠️ Tech Stack

| Layer | Technology |
| :--- | :--- |
| **Backend** | PHP (`PDO` with prepared statements, `password_hash` / `password_verify`, session management) |
| **Database** | MySQL (`primepixel_db`) |
| **Frontend** | HTML5, Tailwind CSS, FontAwesome, Space Grotesk & Plus Jakarta Sans |
| **Client Logic** | Vanilla JavaScript (`fetch` AJAX, Drag & Drop API, `localStorage` / `sessionStorage`) |

---

## 🖼️ Screenshots

| Storefront & Hero | Digital Printing Calculator |
| :---: | :---: |
| ![Storefront Hero](screenshots/home-hero.png) | ![Printing Calculator](screenshots/print-calculator.png) |

| My Orders & Contact | Admin Control Center |
| :---: | :---: |
| ![My Orders & Contact](screenshots/my-orders-contact.png) | ![Admin Panel](screenshots/admin-panel.png) |

---

## 🚀 Local Setup (XAMPP)

1. **Clone or copy the project** into your XAMPP `htdocs` folder (for example, `htdocs/primepixel`).
2. **Start Apache & MySQL** from the XAMPP Control Panel.
3. **Create the database:** Open `phpMyAdmin` (`http://localhost/phpmyadmin`) and create a database named `primepixel_db` (`utf8mb4_unicode_ci`).
4. **Ensure required tables exist:** Make sure your schema includes `users`, `services`, `printing_rates` (with row `id = 1`), `popups`, and `activity_logs` (`hero_settings` and `special_messages` are auto-created on first run, and missing columns on `orders` / `services` are checked automatically).
5. **Run the app:** Visit `http://localhost/primepixel/index.php` in your browser.

---

## 👨‍💻 Author

Developed by **Garuka Maduhansa**

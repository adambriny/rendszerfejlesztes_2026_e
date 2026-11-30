-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Gép: 127.0.0.1
-- Létrehozás ideje: 2026. Nov 30. 20:41
-- Kiszolgáló verziója: 10.4.32-MariaDB
-- PHP verzió: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Adatbázis: `webshop_db`
--

-- --------------------------------------------------------

--
-- Tábla szerkezet ehhez a táblához `categories`
--

CREATE TABLE `categories` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- A tábla adatainak kiíratása `categories`
--

INSERT INTO `categories` (`id`, `name`, `description`) VALUES
(1, 'Elektronika', 'Telefonok, laptopok, alkatrészek és egyéb műszaki cikkek'),
(2, 'Ruházat és kiegészítők', 'Férfi, női és gyermek ruházat, cipők, táskák'),
(3, 'Otthon és kert', 'Bútorok, lakberendezés, kerti szerszámok'),
(4, 'Sport és szabadidő', 'Kerékpárok, fitnesz eszközök, kempingfelszerelés'),
(5, 'Könyvek és média', 'Szakkönyvek, regények, filmek, videojátékok'),
(6, 'Egyéb', 'Minden más kategóriába nem sorolható termék'),
(7, 'Szépségápolás', 'Tusfurdő,Sampon, Parfüm');

-- --------------------------------------------------------

--
-- Tábla szerkezet ehhez a táblához `listings`
--

CREATE TABLE `listings` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `category_id` int(11) NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` text NOT NULL,
  `price` decimal(10,2) NOT NULL,
  `condition` varchar(50) NOT NULL,
  `status` enum('active','sold','inactive') NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- A tábla adatainak kiíratása `listings`
--

INSERT INTO `listings` (`id`, `user_id`, `category_id`, `title`, `description`, `price`, `condition`, `status`, `created_at`, `updated_at`) VALUES
(1, 1, 6, 'Fürdő kacsa', 'Ez egy egyszerű fürdőkacsa', 1500.00, 'good', 'active', '2026-11-30 18:47:26', '2026-11-30 18:47:26'),
(2, 5, 1, 'Apple MacBook Air M1 8GB/256GB', 'Megkímélt állapotú, karcmentes házú MacBook Air eredeti töltővel és dobozával. Akkumulátor 91%-os.', 215000.00, 'like_new', 'active', '2026-11-10 10:15:00', '2026-11-30 19:05:49'),
(3, 6, 1, 'Logitech MX Master 3S vezeték nélküli egér', 'Keveset használt, halk kattintású ergonomikus egér USB-C kábellel és Logi Bolt vevővel.', 24500.00, 'like_new', 'active', '2026-11-11 13:30:00', '2026-11-30 19:05:49'),
(4, 7, 4, 'Gepida Alboin 200 trekking kerékpár', '28-as kerékméret, 52 cm-es alumínium váz, Shimano váltóval, frissen szervizelve, sárvédővel.', 89000.00, 'good', 'active', '2026-11-12 08:45:00', '2026-11-30 19:05:49'),
(5, 5, 5, 'Tiszta kód (Robert C. Martin) szakkönyv', 'Magyar nyelvű kiadás, egyszer olvasott, gyűrődésmentes állapotban szoftverfejlesztőknek.', 7500.00, 'new', 'active', '2026-11-13 17:10:00', '2026-11-30 19:05:49'),
(6, 6, 3, 'IKEA Markus ergonomikus forgószék', 'Fekete szövet borítású irodai szék állítható magassággal és dönthető háttámlával. Személyes átvétel Szegeden.', 32000.00, 'good', 'active', '2026-11-14 15:20:00', '2026-11-30 19:05:49'),
(7, 7, 2, 'Nike Air Force 1 Low fehér (43-as)', 'Eredeti dobozában, kétszer viselt, talpa tiszta és kopásmentes.', 28000.00, 'like_new', 'sold', '2026-11-15 12:00:00', '2026-11-30 19:26:18'),
(8, 6, 1, 'Régi DDR4 16GB (2x8GB) 3200MHz RAM kit', 'Gépbővítés miatt eladóvá vált hibátlan memóriapár, jelenleg szüneteltetett hirdetés.', 12000.00, 'fair', 'inactive', '2026-11-05 19:00:00', '2026-11-30 19:05:49'),
(9, 8, 1, 'Gyanúsan olcsó csúcstelefon', 'Tiltott felhasználó hirdetése – a főoldalon nem jelenhet meg.', 15000.00, 'new', 'active', '2026-11-16 09:00:00', '2026-11-30 19:05:49'),
(10, 6, 1, 'Sony PlayStation 5 Digital Edition', 'Két kontrollerrel és gyári kábelekkel, tökéletes műszaki állapotban.', 145000.00, 'like_new', 'sold', '2026-11-02 14:00:00', '2026-11-30 19:05:49'),
(11, 5, 6, 'DeLonghi Dedica eszpresszó kávéfőző', 'Karos kávéfőző tejhabosítóval, rendszeresen vízkőtelenítve, dobozában.', 42000.00, 'good', 'sold', '2026-11-04 11:30:00', '2026-11-30 19:05:49');

-- --------------------------------------------------------

--
-- Tábla szerkezet ehhez a táblához `listing_images`
--

CREATE TABLE `listing_images` (
  `id` int(11) NOT NULL,
  `listing_id` int(11) NOT NULL,
  `image_path` varchar(255) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- A tábla adatainak kiíratása `listing_images`
--

INSERT INTO `listing_images` (`id`, `listing_id`, `image_path`, `sort_order`) VALUES
(1, 1, 'uploads/e51551e1336420add15c58909ee2a9cf.jpg', 0);

-- --------------------------------------------------------

--
-- Tábla szerkezet ehhez a táblához `orders`
--

CREATE TABLE `orders` (
  `id` int(11) NOT NULL,
  `buyer_id` int(11) NOT NULL,
  `status` enum('pending','paid','shipped','completed','cancelled') NOT NULL DEFAULT 'pending',
  `total_amount` decimal(10,2) NOT NULL,
  `delivery_address` varchar(255) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- A tábla adatainak kiíratása `orders`
--

INSERT INTO `orders` (`id`, `buyer_id`, `status`, `total_amount`, `delivery_address`, `created_at`) VALUES
(1, 1, 'completed', 145000.00, '6722 Szeged, Tisza Lajos krt. 42.', '2026-11-08 16:10:00'),
(2, 7, 'shipped', 42000.00, '6725 Szeged, Kálvária sgt. 55.', '2026-11-15 18:25:00'),
(3, 1, 'paid', 28000.00, '7030 Paks (Tolna), Szérűs u. 1/A | Fizetés: Bankkártya', '2026-11-30 19:26:18');

-- --------------------------------------------------------

--
-- Tábla szerkezet ehhez a táblához `order_items`
--

CREATE TABLE `order_items` (
  `id` int(11) NOT NULL,
  `order_id` int(11) NOT NULL,
  `listing_id` int(11) NOT NULL,
  `seller_id` int(11) NOT NULL,
  `unit_price` decimal(10,2) NOT NULL,
  `quantity` int(11) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- A tábla adatainak kiíratása `order_items`
--

INSERT INTO `order_items` (`id`, `order_id`, `listing_id`, `seller_id`, `unit_price`, `quantity`) VALUES
(1, 1, 10, 6, 145000.00, 1),
(2, 2, 11, 5, 42000.00, 1),
(3, 3, 7, 7, 28000.00, 1);

-- --------------------------------------------------------

--
-- Tábla szerkezet ehhez a táblához `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `role` enum('user','admin') NOT NULL DEFAULT 'user',
  `status` enum('active','banned') NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- A tábla adatainak kiíratása `users`
--

INSERT INTO `users` (`id`, `name`, `email`, `password_hash`, `phone`, `address`, `role`, `status`, `created_at`) VALUES
(1, 'Molnár Márton', 'mboy23362@gmail.com', '$2y$10$Po0bUKCoKs2E4xewNsRvIunjhfHi7k8qlMaGfDgi./zuKsUjuG8PO', NULL, NULL, 'user', 'active', '2026-11-18 19:35:36'),
(2, 'Molnár Anna', 'mboy23372@gmail.com', '$2y$10$MrwNFQDzlj63KY1U4pUsROHBDAFwd.dIFMVhuPT2kCPV14HB/lj5y', NULL, NULL, 'user', 'active', '2026-11-18 19:43:36'),
(3, 'Gáspár Bea', 'beavagyok17@gmail.com', '$2y$10$sDp2W4JnjnQtVRULasRdW.pokIS1GZqrv8p02Ng/c8BFpaUA9zOge', NULL, NULL, 'user', 'active', '2026-11-18 19:47:06'),
(4, 'Rendszer Admin', 'admin@piacter.hu', '$2y$10$.vGA1O9wmRjrwAVXD98HNOgsNpDczlqm3Jq7KnEd1rVAGv3Fykk1a', '+36 30 100 0001', '6720 Szeged, Dugonics tér 13.', 'admin', 'active', '2026-11-30 19:03:53'),
(5, 'Apró Dobos Gáspár', 'gaspar@piacter.hu', '$2y$10$.vGA1O9wmRjrwAVXD98HNOgsNpDczlqm3Jq7KnEd1rVAGv3Fykk1a', '+36 30 234 5678', '6722 Szeged, Tisza Lajos krt. 42.', 'user', 'active', '2026-11-30 19:03:53'),
(6, 'Kiss Dominik', 'dominik@piacter.hu', '$2y$10$.vGA1O9wmRjrwAVXD98HNOgsNpDczlqm3Jq7KnEd1rVAGv3Fykk1a', '+36 20 345 6789', '6724 Szeged, Rókusi krt. 18.', 'user', 'active', '2026-11-30 19:03:53'),
(7, 'Molnár Márton', 'marton@piacter.hu', '$2y$10$.vGA1O9wmRjrwAVXD98HNOgsNpDczlqm3Jq7KnEd1rVAGv3Fykk1a', '+36 70 456 7890', '6725 Szeged, Kálvária sgt. 55.', 'user', 'active', '2026-11-30 19:03:53'),
(8, 'Tiltott Felhasználó', 'tiltott@piacter.hu', '$2y$10$.vGA1O9wmRjrwAVXD98HNOgsNpDczlqm3Jq7KnEd1rVAGv3Fykk1a', NULL, NULL, 'user', 'banned', '2026-11-30 19:03:53');

--
-- Indexek a kiírt táblákhoz
--

--
-- A tábla indexei `categories`
--
ALTER TABLE `categories`
  ADD PRIMARY KEY (`id`);

--
-- A tábla indexei `listings`
--
ALTER TABLE `listings`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `category_id` (`category_id`);

--
-- A tábla indexei `listing_images`
--
ALTER TABLE `listing_images`
  ADD PRIMARY KEY (`id`),
  ADD KEY `listing_id` (`listing_id`);

--
-- A tábla indexei `orders`
--
ALTER TABLE `orders`
  ADD PRIMARY KEY (`id`),
  ADD KEY `buyer_id` (`buyer_id`);

--
-- A tábla indexei `order_items`
--
ALTER TABLE `order_items`
  ADD PRIMARY KEY (`id`),
  ADD KEY `order_id` (`order_id`),
  ADD KEY `listing_id` (`listing_id`),
  ADD KEY `seller_id` (`seller_id`);

--
-- A tábla indexei `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`);

--
-- A kiírt táblák AUTO_INCREMENT értéke
--

--
-- AUTO_INCREMENT a táblához `categories`
--
ALTER TABLE `categories`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT a táblához `listings`
--
ALTER TABLE `listings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- AUTO_INCREMENT a táblához `listing_images`
--
ALTER TABLE `listing_images`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT a táblához `orders`
--
ALTER TABLE `orders`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT a táblához `order_items`
--
ALTER TABLE `order_items`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT a táblához `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=14;

--
-- Megkötések a kiírt táblákhoz
--

--
-- Megkötések a táblához `listings`
--
ALTER TABLE `listings`
  ADD CONSTRAINT `listings_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `listings_ibfk_2` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`);

--
-- Megkötések a táblához `listing_images`
--
ALTER TABLE `listing_images`
  ADD CONSTRAINT `listing_images_ibfk_1` FOREIGN KEY (`listing_id`) REFERENCES `listings` (`id`) ON DELETE CASCADE;

--
-- Megkötések a táblához `orders`
--
ALTER TABLE `orders`
  ADD CONSTRAINT `orders_ibfk_1` FOREIGN KEY (`buyer_id`) REFERENCES `users` (`id`);

--
-- Megkötések a táblához `order_items`
--
ALTER TABLE `order_items`
  ADD CONSTRAINT `order_items_ibfk_1` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `order_items_ibfk_2` FOREIGN KEY (`listing_id`) REFERENCES `listings` (`id`),
  ADD CONSTRAINT `order_items_ibfk_3` FOREIGN KEY (`seller_id`) REFERENCES `users` (`id`);
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
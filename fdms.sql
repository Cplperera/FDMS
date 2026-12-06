-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 07, 2026 at 11:10 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.0.30

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `fdms`
--

-- --------------------------------------------------------

--
-- Table structure for table `audit_logs`
--

CREATE TABLE `audit_logs` (
  `id` bigint(20) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `object_type` varchar(100) DEFAULT NULL,
  `object_id` bigint(20) DEFAULT NULL,
  `old_values` longtext DEFAULT NULL,
  `new_values` longtext DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `designations`
--

CREATE TABLE `designations` (
  `id` int(11) NOT NULL,
  `designation_name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `status` enum('Active','Inactive') NOT NULL DEFAULT 'Active',
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `designations`
--

INSERT INTO `designations` (`id`, `designation_name`, `description`, `status`, `created_by`, `created_at`, `updated_at`) VALUES
(1, 'Ambassador', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(2, 'High Commissioner', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(3, 'Deputy Head of Mission', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(4, 'Minister', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(5, 'Minister Counsellor', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(6, 'Counsellor', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(7, 'First Secretary', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(8, 'Second Secretary', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(9, 'Third Secretary', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(10, 'Defence Attaché', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(11, 'Deputy Defence Attaché', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(12, 'Commercial Attaché', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(13, 'Political Officer', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(14, 'Consul General', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(15, 'Consul', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(16, 'Deputy Consul', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10'),
(17, 'Other', NULL, 'Active', 1, '2026-11-06 10:16:10', '2026-11-06 10:16:10');

-- --------------------------------------------------------

--
-- Table structure for table `events`
--

CREATE TABLE `events` (
  `id` int(11) NOT NULL,
  `event_no` varchar(50) NOT NULL,
  `event_title` varchar(255) NOT NULL,
  `delegation_name` varchar(200) DEFAULT NULL,
  `country` varchar(100) DEFAULT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `description` text DEFAULT NULL,
  `status` enum('Planned','Ongoing','Completed','Cancelled') DEFAULT 'Planned',
  `created_by` int(11) NOT NULL,
  `is_deleted` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `events`
--

INSERT INTO `events` (`id`, `event_no`, `event_title`, `delegation_name`, `country`, `start_date`, `end_date`, `description`, `status`, `created_by`, `is_deleted`, `created_at`, `updated_at`) VALUES
(1, 'EVT/2026/0001', 'US Ambassador Visit to Sri Lanaka', 'Jhon Maclaude Ambassador of the US', 'United State', '2026-11-01', '2026-11-03', 'He Visit at Jaffna, Vavniya and Colombo', 'Completed', 1, 0, '2026-11-06 06:34:25', '2026-11-07 07:33:40'),
(2, 'EVT/2026/0002', 'Indian High Commissioner  Visit to Sri Lanka', 'Santosh Ja', 'India', '2026-11-07', '2026-11-10', 'Visit to Up Country', 'Ongoing', 1, 0, '2026-11-07 07:07:02', '2026-11-07 07:33:40');

-- --------------------------------------------------------

--
-- Table structure for table `event_attachments`
--

CREATE TABLE `event_attachments` (
  `id` int(11) NOT NULL,
  `event_id` int(11) NOT NULL,
  `original_filename` varchar(255) NOT NULL,
  `stored_filename` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `mime_type` varchar(150) DEFAULT NULL,
  `file_size` bigint(20) DEFAULT NULL,
  `uploaded_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `event_incidents`
--

CREATE TABLE `event_incidents` (
  `id` int(11) NOT NULL,
  `event_id` int(11) NOT NULL,
  `incident_no` varchar(50) NOT NULL,
  `incident_date` date NOT NULL,
  `incident_time` time DEFAULT NULL,
  `incident_title` varchar(255) NOT NULL,
  `group_id` int(11) NOT NULL,
  `type_id` int(11) NOT NULL,
  `subtype_id` int(11) NOT NULL,
  `location_country` varchar(100) DEFAULT NULL,
  `location_district` varchar(100) DEFAULT NULL,
  `location_city` varchar(100) DEFAULT NULL,
  `location_name` varchar(255) DEFAULT NULL,
  `location_address` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `status` enum('Draft','Recorded','Verified','Archived') DEFAULT 'Recorded',
  `created_by` int(11) NOT NULL,
  `is_deleted` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `event_incidents`
--

INSERT INTO `event_incidents` (`id`, `event_id`, `incident_no`, `incident_date`, `incident_time`, `incident_title`, `group_id`, `type_id`, `subtype_id`, `location_country`, `location_district`, `location_city`, `location_name`, `location_address`, `description`, `remarks`, `status`, `created_by`, `is_deleted`, `created_at`, `updated_at`) VALUES
(1, 1, 'EVT/2026/0001/INC/001', '2026-11-01', '18:00:00', 'visit to Jaffna and met tamil peoples', 1, 1, 2, 'Sri Lanka', 'Jaffna', 'Nallur', 'Nallur', 'nallur', 'discussed about disappearance', '', 'Recorded', 1, 0, '2026-11-06 07:36:03', '2026-11-06 09:25:47'),
(2, 2, 'EVT/2026/0002/INC/001', '2026-11-07', '23:00:00', 'Visit to Kandy', 1, 1, 1, 'Sri Lanka', 'Kandy', 'Kandy', 'Central province Governors office', '', 'meeting about poor person\'s land issues with mayor of the Central Province', 'donation to 50 peoples (5000LKRx50)', 'Recorded', 1, 0, '2026-11-07 07:12:18', '2026-11-07 07:53:06');

-- --------------------------------------------------------

--
-- Table structure for table `event_members`
--

CREATE TABLE `event_members` (
  `id` int(11) NOT NULL,
  `event_id` int(11) NOT NULL,
  `person_id` int(11) NOT NULL,
  `member_role` varchar(150) DEFAULT NULL,
  `is_head_of_delegation` tinyint(1) DEFAULT 0,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `event_members`
--

INSERT INTO `event_members` (`id`, `event_id`, `person_id`, `member_role`, `is_head_of_delegation`, `notes`, `created_at`) VALUES
(1, 2, 3, 'High Commissioner', 1, NULL, '2026-11-07 07:07:02');

-- --------------------------------------------------------

--
-- Table structure for table `event_organizations`
--

CREATE TABLE `event_organizations` (
  `id` int(11) NOT NULL,
  `event_id` int(11) NOT NULL,
  `organization_id` int(11) NOT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `event_organizations`
--

INSERT INTO `event_organizations` (`id`, `event_id`, `organization_id`, `notes`, `created_at`) VALUES
(1, 2, 2, NULL, '2026-11-07 07:07:02');

-- --------------------------------------------------------

--
-- Table structure for table `event_sequences`
--

CREATE TABLE `event_sequences` (
  `event_year` smallint(5) UNSIGNED NOT NULL,
  `last_number` int(10) UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `event_sequences`
--

INSERT INTO `event_sequences` (`event_year`, `last_number`) VALUES
(2026, 2);

-- --------------------------------------------------------

--
-- Table structure for table `incident_attachments`
--

CREATE TABLE `incident_attachments` (
  `id` int(11) NOT NULL,
  `incident_id` int(11) NOT NULL,
  `image_number` int(11) NOT NULL,
  `image_reference` varchar(100) DEFAULT NULL,
  `original_filename` varchar(255) NOT NULL,
  `stored_filename` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `mime_type` varchar(150) DEFAULT NULL,
  `file_size` bigint(20) DEFAULT NULL,
  `uploaded_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `incident_attachments`
--

INSERT INTO `incident_attachments` (`id`, `incident_id`, `image_number`, `image_reference`, `original_filename`, `stored_filename`, `file_path`, `mime_type`, `file_size`, `uploaded_by`, `created_at`) VALUES
(3, 2, 2, NULL, 'visit-of-his-excellency-santosh-jha-high-12.jpg', 'EVT/2026/0002/INC/001-2.jpg', 'uploads/incidents/EVT_2026_0002_INC_001-2.jpg', 'image/jpeg', 470639, 1, '2026-11-07 09:13:22');

-- --------------------------------------------------------

--
-- Table structure for table `incident_groups`
--

CREATE TABLE `incident_groups` (
  `id` int(11) NOT NULL,
  `group_name` varchar(150) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `status` enum('Active','Inactive') DEFAULT 'Active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `incident_groups`
--

INSERT INTO `incident_groups` (`id`, `group_name`, `description`, `status`, `created_at`) VALUES
(1, 'Meeting', 'Meetings and discussions', 'Active', '2026-11-01 17:06:38'),
(2, 'Visit', 'Official and other visits', 'Active', '2026-11-01 17:06:38'),
(3, 'Ceremony', 'Official ceremonies and functions', 'Active', '2026-11-01 17:06:38');

-- --------------------------------------------------------

--
-- Table structure for table `incident_image_sequences`
--

CREATE TABLE `incident_image_sequences` (
  `incident_id` int(11) NOT NULL,
  `last_number` int(11) NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `incident_image_sequences`
--

INSERT INTO `incident_image_sequences` (`incident_id`, `last_number`, `updated_at`) VALUES
(2, 2, '2026-11-07 09:13:22');

-- --------------------------------------------------------

--
-- Table structure for table `incident_participants`
--

CREATE TABLE `incident_participants` (
  `id` int(11) NOT NULL,
  `incident_id` int(11) NOT NULL,
  `person_id` int(11) NOT NULL,
  `participation_role` varchar(150) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `incident_sequences`
--

CREATE TABLE `incident_sequences` (
  `event_id` int(11) NOT NULL,
  `last_number` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `incident_sequences`
--

INSERT INTO `incident_sequences` (`event_id`, `last_number`, `updated_at`) VALUES
(1, 1, '2026-11-06 07:36:03'),
(2, 1, '2026-11-07 07:12:18');

-- --------------------------------------------------------

--
-- Table structure for table `incident_subtypes`
--

CREATE TABLE `incident_subtypes` (
  `id` int(11) NOT NULL,
  `type_id` int(11) NOT NULL,
  `subtype_name` varchar(150) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `status` enum('Active','Inactive') DEFAULT 'Active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `incident_subtypes`
--

INSERT INTO `incident_subtypes` (`id`, `type_id`, `subtype_name`, `description`, `status`, `created_at`) VALUES
(1, 1, 'About Infrastructure', NULL, 'Active', '2026-11-01 17:06:39'),
(2, 1, 'About Human Rights', NULL, 'Active', '2026-11-01 17:06:39'),
(3, 1, 'About Education', NULL, 'Active', '2026-11-01 17:06:39'),
(4, 2, 'Political Discussions', NULL, 'Active', '2026-11-01 17:06:39'),
(5, 3, 'Official Discussions', NULL, 'Active', '2026-11-01 17:06:40'),
(6, 4, 'Institutional Visit', NULL, 'Active', '2026-11-01 17:06:40'),
(7, 4, 'Site Inspection', NULL, 'Active', '2026-11-01 17:06:40'),
(8, 5, 'Cultural Programme', NULL, 'Active', '2026-11-01 17:06:40'),
(9, 6, 'Opening Ceremony', NULL, 'Active', '2026-11-01 17:06:40'),
(10, 1, 'Donation', 'Donation to Civil Persons', 'Active', '2026-11-07 09:46:14');

-- --------------------------------------------------------

--
-- Table structure for table `incident_types`
--

CREATE TABLE `incident_types` (
  `id` int(11) NOT NULL,
  `group_id` int(11) NOT NULL,
  `type_name` varchar(150) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `status` enum('Active','Inactive') DEFAULT 'Active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `incident_types`
--

INSERT INTO `incident_types` (`id`, `group_id`, `type_name`, `description`, `status`, `created_at`) VALUES
(1, 1, 'Civil Society Engagements', NULL, 'Active', '2026-11-01 17:06:38'),
(2, 1, 'Political Engagements', NULL, 'Active', '2026-11-01 17:06:39'),
(3, 1, 'Government Engagements', NULL, 'Active', '2026-11-01 17:06:39'),
(4, 2, 'Official Visits', NULL, 'Active', '2026-11-01 17:06:39'),
(5, 2, 'Cultural Visits', NULL, 'Active', '2026-11-01 17:06:39'),
(6, 3, 'Official Ceremonies', NULL, 'Active', '2026-11-01 17:06:39');

-- --------------------------------------------------------

--
-- Table structure for table `organizations`
--

CREATE TABLE `organizations` (
  `id` int(11) NOT NULL,
  `organization_name` varchar(200) NOT NULL,
  `organization_type` varchar(100) DEFAULT NULL,
  `country` varchar(100) NOT NULL,
  `address` text DEFAULT NULL,
  `contact_number` varchar(50) DEFAULT NULL,
  `email` varchar(150) DEFAULT NULL,
  `website` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `status` enum('Active','Inactive') NOT NULL DEFAULT 'Active',
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `organizations`
--

INSERT INTO `organizations` (`id`, `organization_name`, `organization_type`, `country`, `address`, `contact_number`, `email`, `website`, `description`, `status`, `created_by`, `created_at`, `updated_at`) VALUES
(1, 'United States Embassy in Sri Lanka', 'Embassy', 'United States', '210 Galle, Colombo Rd, Colombo 3', '0112 498 500', NULL, 'https://lk.usembassy.gov/', NULL, 'Active', 1, '2026-11-06 09:56:53', '2026-11-06 10:10:20'),
(2, 'High Commission of India', 'High Commission', 'India', '36, 38 Galle - Colombo Rd, Colombo 3', '0112 327 587', NULL, NULL, NULL, 'Active', 1, '2026-11-06 18:26:31', '2026-11-06 18:26:31');

-- --------------------------------------------------------

--
-- Table structure for table `persons`
--

CREATE TABLE `persons` (
  `id` int(11) NOT NULL,
  `full_name` varchar(200) NOT NULL,
  `designation` varchar(150) DEFAULT NULL,
  `organization` varchar(200) DEFAULT NULL,
  `nationality` varchar(100) DEFAULT NULL,
  `contact_number` varchar(50) DEFAULT NULL,
  `email` varchar(150) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `status` enum('Active','Inactive') DEFAULT 'Active',
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `persons`
--

INSERT INTO `persons` (`id`, `full_name`, `designation`, `organization`, `nationality`, `contact_number`, `email`, `notes`, `status`, `created_by`, `created_at`, `updated_at`) VALUES
(2, 'Eric S. Meyer', 'Ambassador', 'United States Embassy in Sri Lanka', 'United States', NULL, 'abc@gmail.com', '• Ambassador: Eric S. Meyer (29th U.S. Ambassador to Sri Lanka)\r\n• Date Credentials Presented: August 25, 2026 (to President Anura Kumara Dissanayake)\r\n• Arrival Date: August 22, 2026 in Colombo\r\n• Background: Career member of the Senior Foreign Service, previously serving as Senior Bureau Official for the Bureau of South and Central Asian Affairs and Chargé d\'Affaires a.i. at the U.S. Mission to Norway.', 'Active', 1, '2026-11-06 17:33:10', '2026-11-06 19:50:49'),
(3, 'Santosh Jha', NULL, NULL, 'Indian', NULL, NULL, '• Office: High Commission of India, Colombo\r\n• Previous Roles: Ambassador of India to the European Union, Belgium & Luxembourg; Ambassador of India to Uzbekistan; Deputy Chief of Mission in Washington, D.C.', 'Active', 1, '2026-11-06 18:15:06', '2026-11-06 18:15:06');

-- --------------------------------------------------------

--
-- Table structure for table `person_appointments`
--

CREATE TABLE `person_appointments` (
  `id` int(11) NOT NULL,
  `person_id` int(11) NOT NULL,
  `organization_id` int(11) NOT NULL,
  `designation_id` int(11) NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date DEFAULT NULL,
  `appointment_notes` text DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `person_appointments`
--

INSERT INTO `person_appointments` (`id`, `person_id`, `organization_id`, `designation_id`, `start_date`, `end_date`, `appointment_notes`, `notes`, `created_by`, `created_at`, `updated_at`) VALUES
(1, 2, 1, 1, '2026-08-22', '2026-11-07', 'Date Credentials Presented: August 25, 2026 (to President Anura Kumara Dissanayake)', NULL, 1, '2026-11-06 17:35:59', '2026-11-06 20:00:30'),
(2, 3, 2, 2, '2023-12-20', NULL, NULL, NULL, 1, '2026-11-06 18:31:13', '2026-11-06 18:31:13');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `full_name` varchar(150) NOT NULL,
  `username` varchar(80) NOT NULL,
  `email` varchar(150) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `designation` varchar(150) DEFAULT NULL,
  `department` varchar(150) DEFAULT NULL,
  `status` enum('Active','Inactive') DEFAULT 'Active',
  `last_login` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `full_name`, `username`, `email`, `password`, `designation`, `department`, `status`, `last_login`, `created_at`, `updated_at`) VALUES
(1, 'System Administrator', 'admin', NULL, '$2y$10$GNRJHwC3XJtR9sGpGRL.Qerzf3wxhbfIcUowRvzYziDOPZK/Nvl3C', 'System Administrator', 'Administration', 'Active', '2026-11-07 12:27:18', '2026-11-01 17:18:20', '2026-11-07 06:57:18');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_audit_user` (`user_id`),
  ADD KEY `idx_audit_action` (`action`),
  ADD KEY `idx_audit_object` (`object_type`,`object_id`),
  ADD KEY `idx_audit_date` (`created_at`);

--
-- Indexes for table `designations`
--
ALTER TABLE `designations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_designation_name` (`designation_name`),
  ADD KEY `idx_designation_status` (`status`),
  ADD KEY `idx_designation_created_by` (`created_by`);

--
-- Indexes for table `events`
--
ALTER TABLE `events`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `event_no` (`event_no`),
  ADD KEY `created_by` (`created_by`),
  ADD KEY `idx_event_dates` (`start_date`,`end_date`),
  ADD KEY `idx_event_status` (`status`),
  ADD KEY `idx_event_country` (`country`);

--
-- Indexes for table `event_attachments`
--
ALTER TABLE `event_attachments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `event_id` (`event_id`),
  ADD KEY `uploaded_by` (`uploaded_by`);

--
-- Indexes for table `event_incidents`
--
ALTER TABLE `event_incidents`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_event_incident` (`event_id`,`incident_no`),
  ADD KEY `type_id` (`type_id`,`group_id`),
  ADD KEY `subtype_id` (`subtype_id`,`type_id`),
  ADD KEY `created_by` (`created_by`),
  ADD KEY `idx_incident_date` (`incident_date`),
  ADD KEY `idx_incident_event` (`event_id`),
  ADD KEY `idx_incident_location` (`location_district`,`location_city`),
  ADD KEY `idx_incident_classification` (`group_id`,`type_id`,`subtype_id`);

--
-- Indexes for table `event_members`
--
ALTER TABLE `event_members`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_event_person` (`event_id`,`person_id`),
  ADD KEY `person_id` (`person_id`);

--
-- Indexes for table `event_organizations`
--
ALTER TABLE `event_organizations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_event_organization` (`event_id`,`organization_id`),
  ADD KEY `idx_event_id` (`event_id`),
  ADD KEY `idx_organization_id` (`organization_id`);

--
-- Indexes for table `event_sequences`
--
ALTER TABLE `event_sequences`
  ADD PRIMARY KEY (`event_year`);

--
-- Indexes for table `incident_attachments`
--
ALTER TABLE `incident_attachments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_incident_image_number` (`incident_id`,`image_number`),
  ADD KEY `uploaded_by` (`uploaded_by`);

--
-- Indexes for table `incident_groups`
--
ALTER TABLE `incident_groups`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `group_name` (`group_name`);

--
-- Indexes for table `incident_image_sequences`
--
ALTER TABLE `incident_image_sequences`
  ADD PRIMARY KEY (`incident_id`);

--
-- Indexes for table `incident_participants`
--
ALTER TABLE `incident_participants`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_incident_person` (`incident_id`,`person_id`),
  ADD KEY `person_id` (`person_id`);

--
-- Indexes for table `incident_sequences`
--
ALTER TABLE `incident_sequences`
  ADD PRIMARY KEY (`event_id`);

--
-- Indexes for table `incident_subtypes`
--
ALTER TABLE `incident_subtypes`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_type_subtype` (`type_id`,`subtype_name`),
  ADD UNIQUE KEY `unique_subtype_type` (`id`,`type_id`);

--
-- Indexes for table `incident_types`
--
ALTER TABLE `incident_types`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_group_type` (`group_id`,`type_name`),
  ADD UNIQUE KEY `unique_type_group` (`id`,`group_id`);

--
-- Indexes for table `organizations`
--
ALTER TABLE `organizations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_organization_country` (`organization_name`,`country`),
  ADD KEY `idx_organization_name` (`organization_name`),
  ADD KEY `idx_organization_country` (`country`),
  ADD KEY `idx_organization_status` (`status`),
  ADD KEY `idx_organization_created_by` (`created_by`);

--
-- Indexes for table `persons`
--
ALTER TABLE `persons`
  ADD PRIMARY KEY (`id`),
  ADD KEY `created_by` (`created_by`),
  ADD KEY `idx_person_name` (`full_name`);

--
-- Indexes for table `person_appointments`
--
ALTER TABLE `person_appointments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_appointment_person` (`person_id`),
  ADD KEY `idx_appointment_organization` (`organization_id`),
  ADD KEY `idx_appointment_designation` (`designation_id`),
  ADD KEY `idx_appointment_dates` (`start_date`,`end_date`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `username` (`username`),
  ADD UNIQUE KEY `email` (`email`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `audit_logs`
--
ALTER TABLE `audit_logs`
  MODIFY `id` bigint(20) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `designations`
--
ALTER TABLE `designations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=18;

--
-- AUTO_INCREMENT for table `events`
--
ALTER TABLE `events`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `event_attachments`
--
ALTER TABLE `event_attachments`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `event_incidents`
--
ALTER TABLE `event_incidents`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `event_members`
--
ALTER TABLE `event_members`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `event_organizations`
--
ALTER TABLE `event_organizations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `incident_attachments`
--
ALTER TABLE `incident_attachments`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `incident_groups`
--
ALTER TABLE `incident_groups`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `incident_participants`
--
ALTER TABLE `incident_participants`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `incident_subtypes`
--
ALTER TABLE `incident_subtypes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=11;

--
-- AUTO_INCREMENT for table `incident_types`
--
ALTER TABLE `incident_types`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `organizations`
--
ALTER TABLE `organizations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `persons`
--
ALTER TABLE `persons`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `person_appointments`
--
ALTER TABLE `person_appointments`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD CONSTRAINT `audit_logs_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `events`
--
ALTER TABLE `events`
  ADD CONSTRAINT `events_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `event_attachments`
--
ALTER TABLE `event_attachments`
  ADD CONSTRAINT `event_attachments_ibfk_1` FOREIGN KEY (`event_id`) REFERENCES `events` (`id`),
  ADD CONSTRAINT `event_attachments_ibfk_2` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `event_incidents`
--
ALTER TABLE `event_incidents`
  ADD CONSTRAINT `event_incidents_ibfk_1` FOREIGN KEY (`event_id`) REFERENCES `events` (`id`),
  ADD CONSTRAINT `event_incidents_ibfk_2` FOREIGN KEY (`type_id`,`group_id`) REFERENCES `incident_types` (`id`, `group_id`),
  ADD CONSTRAINT `event_incidents_ibfk_3` FOREIGN KEY (`subtype_id`,`type_id`) REFERENCES `incident_subtypes` (`id`, `type_id`),
  ADD CONSTRAINT `event_incidents_ibfk_4` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `event_members`
--
ALTER TABLE `event_members`
  ADD CONSTRAINT `event_members_ibfk_1` FOREIGN KEY (`event_id`) REFERENCES `events` (`id`),
  ADD CONSTRAINT `event_members_ibfk_2` FOREIGN KEY (`person_id`) REFERENCES `persons` (`id`);

--
-- Constraints for table `event_organizations`
--
ALTER TABLE `event_organizations`
  ADD CONSTRAINT `fk_event_org_event` FOREIGN KEY (`event_id`) REFERENCES `events` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_event_org_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON UPDATE CASCADE;

--
-- Constraints for table `incident_attachments`
--
ALTER TABLE `incident_attachments`
  ADD CONSTRAINT `incident_attachments_ibfk_1` FOREIGN KEY (`incident_id`) REFERENCES `event_incidents` (`id`),
  ADD CONSTRAINT `incident_attachments_ibfk_2` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `incident_image_sequences`
--
ALTER TABLE `incident_image_sequences`
  ADD CONSTRAINT `fk_incident_image_sequence_incident` FOREIGN KEY (`incident_id`) REFERENCES `event_incidents` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `incident_participants`
--
ALTER TABLE `incident_participants`
  ADD CONSTRAINT `incident_participants_ibfk_1` FOREIGN KEY (`incident_id`) REFERENCES `event_incidents` (`id`),
  ADD CONSTRAINT `incident_participants_ibfk_2` FOREIGN KEY (`person_id`) REFERENCES `persons` (`id`);

--
-- Constraints for table `incident_sequences`
--
ALTER TABLE `incident_sequences`
  ADD CONSTRAINT `fk_incident_sequence_event` FOREIGN KEY (`event_id`) REFERENCES `events` (`id`) ON UPDATE CASCADE;

--
-- Constraints for table `incident_subtypes`
--
ALTER TABLE `incident_subtypes`
  ADD CONSTRAINT `incident_subtypes_ibfk_1` FOREIGN KEY (`type_id`) REFERENCES `incident_types` (`id`);

--
-- Constraints for table `incident_types`
--
ALTER TABLE `incident_types`
  ADD CONSTRAINT `incident_types_ibfk_1` FOREIGN KEY (`group_id`) REFERENCES `incident_groups` (`id`);

--
-- Constraints for table `persons`
--
ALTER TABLE `persons`
  ADD CONSTRAINT `persons_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `person_appointments`
--
ALTER TABLE `person_appointments`
  ADD CONSTRAINT `fk_appointment_designation` FOREIGN KEY (`designation_id`) REFERENCES `designations` (`id`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_appointment_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_appointment_person` FOREIGN KEY (`person_id`) REFERENCES `persons` (`id`) ON UPDATE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;

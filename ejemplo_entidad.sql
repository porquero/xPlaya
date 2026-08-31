CREATE TABLE `account` (
  `id` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `deleted` tinyint(1) DEFAULT '0',
  `website` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT 'Customer',
  `industry` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sic_code` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `billing_address_street` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `billing_address_city` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `billing_address_state` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `billing_address_country` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `billing_address_postal_code` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `shipping_address_street` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `shipping_address_city` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `shipping_address_state` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `shipping_address_country` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `shipping_address_postal_code` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` mediumtext COLLATE utf8mb4_unicode_ci,
  `created_at` datetime DEFAULT NULL,
  `modified_at` datetime DEFAULT NULL,
  `campaign_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `modified_by_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `assigned_user_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rut_facturacion` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `whatsapp` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nombre_empresa` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `servidor_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `plan_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_inicio` date DEFAULT NULL,
  `usuarioc_panel` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `passc_panel` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `valor_total` double DEFAULT NULL,
  `valor_total_currency` varchar(3) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nombre` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `renovacion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT 'Anual',
  `estado` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT 'Vigente',
  `notificaciones_automticas` tinyint(1) NOT NULL DEFAULT '1',
  `wa_link` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `agencia_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `valor_final` double DEFAULT NULL,
  `valor_final_currency` varchar(3) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `info_n_i_c` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `centro_de_costo_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `permanencia` double DEFAULT NULL,
  `anos_permanencia` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT '< 1',
  `servicios_contratados` mediumtext COLLATE utf8mb4_unicode_ci,
  `fecha_ultimo_movimiento` date DEFAULT NULL,
  `historia_d_n_s` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ping` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `account_contact`
--

CREATE TABLE `account_contact` (
  `id` bigint NOT NULL,
  `account_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contact_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `role` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_inactive` tinyint(1) DEFAULT '0',
  `deleted` tinyint(1) DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `account_document`
--

CREATE TABLE `account_document` (
  `id` bigint NOT NULL,
  `account_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `document_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `deleted` tinyint(1) DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `account_servicio`
--

CREATE TABLE `account_servicio` (
  `id` int NOT NULL,
  `account_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `servicio_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `deleted` tinyint(1) DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `account_servidor`
--

CREATE TABLE `account_servidor` (
  `id` int NOT NULL,
  `account_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `servidor_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `deleted` tinyint(1) DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `account_target_list`
--

CREATE TABLE `account_target_list` (
  `id` bigint NOT NULL,
  `account_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `target_list_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `opted_out` tinyint(1) DEFAULT '0',
  `deleted` tinyint(1) DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Estructura de tabla para la tabla `action_history_record`
--

CREATE TABLE `action_history_record` (
  `id` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL,
  `deleted` tinyint(1) DEFAULT '0',
  `number` int UNSIGNED NOT NULL,
  `data` mediumtext COLLATE utf8mb4_unicode_ci,
  `action` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `ip_address` varchar(39) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `target_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `target_type` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `auth_token_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `auth_log_record_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Índices para tablas volcadas
--

--
-- Indices de la tabla `account`
--
ALTER TABLE `account`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `UNIQ_CREATED_AT_ID` (`created_at`,`id`),
  ADD KEY `IDX_CREATED_AT` (`created_at`,`deleted`),
  ADD KEY `IDX_NAME` (`name`,`deleted`),
  ADD KEY `IDX_ASSIGNED_USER` (`assigned_user_id`,`deleted`),
  ADD KEY `IDX_CAMPAIGN_ID` (`campaign_id`),
  ADD KEY `IDX_CREATED_BY_ID` (`created_by_id`),
  ADD KEY `IDX_MODIFIED_BY_ID` (`modified_by_id`),
  ADD KEY `IDX_ASSIGNED_USER_ID` (`assigned_user_id`),
  ADD KEY `IDX_SERVIDOR_ID` (`servidor_id`),
  ADD KEY `IDX_PLAN_ID` (`plan_id`),
  ADD KEY `IDX_AGENCIA_ID` (`agencia_id`),
  ADD KEY `IDX_CENTRO_DE_COSTO_ID` (`centro_de_costo_id`);

--
-- Indices de la tabla `account_contact`
--
ALTER TABLE `account_contact`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `UNIQ_ACCOUNT_ID_CONTACT_ID` (`account_id`,`contact_id`),
  ADD KEY `IDX_ACCOUNT_ID` (`account_id`),
  ADD KEY `IDX_CONTACT_ID` (`contact_id`);

--
-- Indices de la tabla `account_document`
--
ALTER TABLE `account_document`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `UNIQ_ACCOUNT_ID_DOCUMENT_ID` (`account_id`,`document_id`),
  ADD KEY `IDX_ACCOUNT_ID` (`account_id`),
  ADD KEY `IDX_DOCUMENT_ID` (`document_id`);

--
-- Indices de la tabla `account_servicio`
--
ALTER TABLE `account_servicio`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `UNIQ_ACCOUNT_ID_SERVICIO_ID` (`account_id`,`servicio_id`),
  ADD KEY `IDX_ACCOUNT_ID` (`account_id`),
  ADD KEY `IDX_SERVICIO_ID` (`servicio_id`);

--
-- Indices de la tabla `account_servidor`
--
ALTER TABLE `account_servidor`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `UNIQ_ACCOUNT_ID_SERVIDOR_ID` (`account_id`,`servidor_id`),
  ADD KEY `IDX_ACCOUNT_ID` (`account_id`),
  ADD KEY `IDX_SERVIDOR_ID` (`servidor_id`);

--
-- Indices de la tabla `account_target_list`
--
ALTER TABLE `account_target_list`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `UNIQ_ACCOUNT_ID_TARGET_LIST_ID` (`account_id`,`target_list_id`),
  ADD KEY `IDX_ACCOUNT_ID` (`account_id`),
  ADD KEY `IDX_TARGET_LIST_ID` (`target_list_id`);

--
-- Indices de la tabla `action_history_record`
--
ALTER TABLE `action_history_record`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `UNIQ_NUMBER` (`number`),
  ADD KEY `IDX_USER_ID` (`user_id`),
  ADD KEY `IDX_AUTH_TOKEN_ID` (`auth_token_id`),
  ADD KEY `IDX_AUTH_LOG_RECORD_ID` (`auth_log_record_id`),
  ADD KEY `IDX_TARGET` (`target_type`,`target_id`);

--
-- AUTO_INCREMENT de las tablas volcadas
--

--
-- AUTO_INCREMENT de la tabla `account_contact`
--
ALTER TABLE `account_contact`
  MODIFY `id` bigint NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `account_document`
--
ALTER TABLE `account_document`
  MODIFY `id` bigint NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `account_servicio`
--
ALTER TABLE `account_servicio`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `account_servidor`
--
ALTER TABLE `account_servidor`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `account_target_list`
--
ALTER TABLE `account_target_list`
  MODIFY `id` bigint NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT de la tabla `action_history_record`
--
ALTER TABLE `action_history_record`
  MODIFY `number` int UNSIGNED NOT NULL AUTO_INCREMENT;

CREATE TABLE `servidor` (
  `id` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `deleted` tinyint(1) DEFAULT '0',
  `description` mediumtext COLLATE utf8mb4_unicode_ci,
  `created_at` datetime DEFAULT NULL,
  `modified_at` datetime DEFAULT NULL,
  `created_by_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `modified_by_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `assigned_user_id` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `whm` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ns1` mediumtext COLLATE utf8mb4_unicode_ci,
  `ns2` mediumtext COLLATE utf8mb4_unicode_ci,
  `costo_anual` double DEFAULT NULL,
  `costo_anual_currency` varchar(3) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Índices para tablas volcadas
--

--
-- Indices de la tabla `servidor`
--
ALTER TABLE `servidor`
  ADD PRIMARY KEY (`id`),
  ADD KEY `IDX_NAME` (`name`,`deleted`),
  ADD KEY `IDX_ASSIGNED_USER` (`assigned_user_id`,`deleted`),
  ADD KEY `IDX_CREATED_BY_ID` (`created_by_id`),
  ADD KEY `IDX_MODIFIED_BY_ID` (`modified_by_id`),
  ADD KEY `IDX_ASSIGNED_USER_ID` (`assigned_user_id`);
COMMIT;

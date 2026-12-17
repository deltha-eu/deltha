-- migra-235 (14/12/2026): sanciones y apelaciones (rama feat/moderacion).
-- Cuatro niveles configurables (advertencia, leve, media, grave) con baja de aura y, salvo la advertencia, baneo temporal.
-- El expediente de cada usuario vive en `sanctions`; las apelaciones (una por sancion) en `sanction_appeals`, con su
-- conversacion privada de moderadores en `sanction_messages`. Cada sancion congela la tarifa y el criterio de visibilidad
-- de quien la impuso; cada resolucion congela el suyo. Idempotente.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `sanctions` (
  `sanction_id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `by_id` int unsigned DEFAULT NULL,
  `by_level` enum('mod','admin') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'mod',
  `level` enum('advertencia','leve','media','grave') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'advertencia',
  `original_level` enum('advertencia','leve','media','grave') COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason` varchar(1000) COLLATE utf8mb4_unicode_ci NOT NULL,
  `aura_penalty` decimal(6,3) NOT NULL DEFAULT '0.000',
  `aura_net` decimal(6,3) NOT NULL DEFAULT '0.000',
  `created` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `ends_at` datetime DEFAULT NULL,
  `show_author` tinyint(1) NOT NULL DEFAULT '1',
  `tariff` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `revoked_by` int unsigned DEFAULT NULL,
  PRIMARY KEY (`sanction_id`),
  KEY `idx_sanctions_user` (`user_id`,`sanction_id`),
  KEY `idx_sanctions_ban` (`user_id`,`ends_at`,`revoked_at`),
  CONSTRAINT `fk_sanctions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sanctions_by` FOREIGN KEY (`by_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sanctions_revoked_by` FOREIGN KEY (`revoked_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sanction_appeals` (
  `appeal_id` int unsigned NOT NULL AUTO_INCREMENT,
  `sanction_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `body` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `created` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `resolved_at` datetime DEFAULT NULL,
  `resolved_by` int unsigned DEFAULT NULL,
  `resolved_by_level` enum('mod','admin') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `resolution` enum('retirada','mantenida','modificada') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show_resolver` tinyint(1) NOT NULL DEFAULT '1',
  `response` text COLLATE utf8mb4_unicode_ci,
  `level_before` enum('advertencia','leve','media','grave') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `level_after` enum('advertencia','leve','media','grave') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `aura_returned` decimal(6,3) NOT NULL DEFAULT '0.000',
  `aura_charged` decimal(6,3) NOT NULL DEFAULT '0.000',
  `ban_before` datetime DEFAULT NULL,
  `ban_after` datetime DEFAULT NULL,
  PRIMARY KEY (`appeal_id`),
  UNIQUE KEY `uq_sanction_appeals_sanction` (`sanction_id`),
  KEY `idx_sanction_appeals_user` (`user_id`,`appeal_id`),
  KEY `idx_sanction_appeals_pending` (`resolved_at`,`appeal_id`),
  CONSTRAINT `fk_sanction_appeals_sanction` FOREIGN KEY (`sanction_id`) REFERENCES `sanctions` (`sanction_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sanction_appeals_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sanction_appeals_resolved_by` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sanction_messages` (
  `message_id` int unsigned NOT NULL AUTO_INCREMENT,
  `appeal_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `body` varchar(1000) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`message_id`),
  KEY `idx_sanction_messages_appeal` (`appeal_id`,`message_id`),
  CONSTRAINT `fk_sanction_messages_appeal` FOREIGN KEY (`appeal_id`) REFERENCES `sanction_appeals` (`appeal_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sanction_messages_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Avisos nuevos: sancion al usuario, respuesta a su apelacion, apelacion nueva al staff y mensaje del debate del staff.
SET @ya = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'kind' AND COLUMN_TYPE LIKE '%appeal_message%');
SET @sql = IF(@ya = 0, "ALTER TABLE notifications MODIFY kind ENUM('mention_comment','reply_comment','mention_chat','reply_chat','dm','mention_story','thread_comment','mod_message','reply_story','sanction','appeal_response','appeal_new','appeal_message') NOT NULL", "SELECT 'notifications.kind ya admite los avisos de sanciones'");
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

-- Tarifa y criterio de identidad por defecto; todo editable en Admin -> Config.
INSERT IGNORE INTO config (ckey, cvalue, descr) VALUES
('sancion_advertencia_aura', '1',  'Sanciones (migra-235): aura que resta una advertencia (sin baneo; el aura no se devuelve salvo apelacion aceptada)'),
('sancion_leve_aura',        '2',  'Sanciones (migra-235): aura que resta una sancion leve'),
('sancion_leve_dias',        '1',  'Sanciones (migra-235): dias de baneo de una sancion leve; 0 = sin baneo'),
('sancion_media_aura',       '5',  'Sanciones (migra-235): aura que resta una sancion media'),
('sancion_media_dias',       '7',  'Sanciones (migra-235): dias de baneo de una sancion media; 0 = sin baneo'),
('sancion_grave_aura',       '10', 'Sanciones (migra-235): aura que resta una sancion grave'),
('sancion_grave_dias',       '30', 'Sanciones (migra-235): dias de baneo de una sancion grave; 0 = sin baneo'),
('sancion_mostrar_autor',    '1',  'Sanciones (migra-235): mostrar el nick de quien impone y de quien resuelve las apelaciones; cada sancion congela el valor vigente al imponerse o resolverse; 0 = sale «moderacion»');

-- Apartado «Sanciones» en /normas (los diez idiomas), con los marcadores que page_body() rellena con la config.
-- Si la pagina ya lleva {sancionleveaura} no se vuelve a tocar. Se anade al final del cuerpo.
SET @t = '<h2>Sanciones</h2>
<p>Si alguien incumple las normas, la moderación puede sancionarle. Hay cuatro niveles, con cifras configurables que se ven aquí mismo: una <b>advertencia</b> resta <b>{sancionadvertenciaaura} de aura</b> y no lleva baneo; una sanción <b>leve</b> resta <b>{sancionleveaura} de aura</b> y bloquea la cuenta <b>{sancionlevedias}</b> días; una <b>media</b>, <b>{sancionmediaaura} de aura</b> y <b>{sancionmediadias}</b> días; y una <b>grave</b>, <b>{sanciongraveaura} de aura</b> y <b>{sanciongravedias}</b> días. La sanción se argumenta, queda siempre visible en el perfil de la persona sancionada y se avisa de ella. El aura y el baneo no se recuperan solos: si la apelación se acepta, se retira la sanción (o se rebaja) y se devuelve el aura que corresponda.</p>';
UPDATE pages SET body = CONCAT(body, '\n\n', @t) WHERE slug = 'normas' AND body NOT LIKE '%{sancionleveaura}%';

SET @t = '<h2>Sancions</h2>
<p>Si algú incompleix les normes, la moderació pot sancionar-lo. Hi ha quatre nivells, amb xifres configurables que es veuen aquí mateix: una <b>advertència</b> resta <b>{sancionadvertenciaaura} d''aura</b> i no porta bloqueig; una sanció <b>lleu</b> resta <b>{sancionleveaura} d''aura</b> i bloqueja el compte <b>{sancionlevedias}</b> dies; una <b>mitjana</b>, <b>{sancionmediaaura} d''aura</b> i <b>{sancionmediadias}</b> dies; i una <b>greu</b>, <b>{sanciongraveaura} d''aura</b> i <b>{sanciongravedias}</b> dies. La sanció s''argumenta, queda sempre visible al perfil de la persona sancionada i se n''avisa. L''aura i el bloqueig no es recuperen sols: si l''apel·lació s''accepta, es retira la sanció (o es rebaixa) i es torna l''aura que correspongui.</p>';
UPDATE pages SET body = CONCAT(body, '\n\n', @t) WHERE slug = 'normas.ca' AND body NOT LIKE '%{sancionleveaura}%';

SET @t = '<h2>Sancións</h2>
<p>Se alguén incumpre as normas, a moderación pode sancionalo. Hai catro niveis, con cifras configurables que se ven aquí mesmo: unha <b>advertencia</b> resta <b>{sancionadvertenciaaura} de aura</b> e non leva bloqueo; unha sanción <b>leve</b> resta <b>{sancionleveaura} de aura</b> e bloquea a conta <b>{sancionlevedias}</b> días; unha <b>media</b>, <b>{sancionmediaaura} de aura</b> e <b>{sancionmediadias}</b> días; e unha <b>grave</b>, <b>{sanciongraveaura} de aura</b> e <b>{sanciongravedias}</b> días. A sanción argumenta-se, queda sempre visible no perfil da persoa sancionada e avísase dela. A aura e o bloqueo non se recuperan sos: se a apelación se acepta, retírase a sanción (ou rebáixase) e devólvese a aura que corresponda.</p>';
UPDATE pages SET body = CONCAT(body, '\n\n', @t) WHERE slug = 'normas.gl' AND body NOT LIKE '%{sancionleveaura}%';

SET @t = '<h2>Zigorrak</h2>
<p>Norbaitek arauak hausten baditu, moderazioak zigor diezaioke. Lau maila daude, hemen bertan ikusten diren konfigura daitezkeen zenbakiekin: <b>oharpenak</b> <b>{sancionadvertenciaaura} aura</b> kentzen du eta ez du blokeorik; <b>zigor arinak</b> <b>{sancionleveaura} aura</b> kentzen ditu eta kontua <b>{sancionlevedias}</b> egunez blokeatzen du; <b>ertainak</b>, <b>{sancionmediaaura} aura</b> eta <b>{sancionmediadias}</b> egun; eta <b>larriak</b>, <b>{sanciongraveaura} aura</b> eta <b>{sanciongravedias}</b> egun. Zigorrak argudiatuta egon behar du, beti ikusgai geratzen da zigortuaren profilean eta abisua ematen da. Aura eta blokeoa ez dira beren kasa berreskuratzen: apelazioa onartzen bada, zigorra kentzen da (edo jaisten) eta dagokion aura itzultzen da.</p>';
UPDATE pages SET body = CONCAT(body, '\n\n', @t) WHERE slug = 'normas.eu' AND body NOT LIKE '%{sancionleveaura}%';

SET @t = '<h2>Sanctions</h2>
<p>If someone breaks the rules, moderation may sanction them. There are four levels, with configurable figures shown right here: a <b>warning</b> deducts <b>{sancionadvertenciaaura} aura</b> and carries no ban; a <b>minor</b> sanction deducts <b>{sancionleveaura} aura</b> and blocks the account for <b>{sancionlevedias}</b> days; a <b>medium</b> one, <b>{sancionmediaaura} aura</b> and <b>{sancionmediadias}</b> days; and a <b>serious</b> one, <b>{sanciongraveaura} aura</b> and <b>{sanciongravedias}</b> days. The sanction is argued, always remains visible on the sanctioned person''s profile and is notified. Aura and the ban do not recover on their own: if the appeal is accepted, the sanction is withdrawn (or reduced) and the corresponding aura is returned.</p>';
UPDATE pages SET body = CONCAT(body, '\n\n', @t) WHERE slug = 'normas.en' AND body NOT LIKE '%{sancionleveaura}%';

SET @t = '<h2>Sanctions</h2>
<p>Si quelqu''un enfreint les règles, la modération peut le sanctionner. Il existe quatre niveaux, avec des chiffres configurables affichés ici même : un <b>avertissement</b> retire <b>{sancionadvertenciaaura} d''aura</b> et n''entraîne aucun bannissement ; une sanction <b>légère</b> retire <b>{sancionleveaura} d''aura</b> et bloque le compte <b>{sancionlevedias}</b> jours ; une <b>moyenne</b>, <b>{sancionmediaaura} d''aura</b> et <b>{sancionmediadias}</b> jours ; et une <b>grave</b>, <b>{sanciongraveaura} d''aura</b> et <b>{sanciongravedias}</b> jours. La sanction est motivée, reste toujours visible sur le profil de la personne sanctionnée et fait l''objet d''une notification. L''aura et le bannissement ne reviennent pas d''eux-mêmes : si l''appel est accepté, la sanction est retirée (ou réduite) et l''aura correspondante est restituée.</p>';
UPDATE pages SET body = CONCAT(body, '\n\n', @t) WHERE slug = 'normas.fr' AND body NOT LIKE '%{sancionleveaura}%';

SET @t = '<h2>Sanktionen</h2>
<p>Wer gegen die Regeln verstößt, kann von der Moderation sanktioniert werden. Es gibt vier Stufen, mit hier angezeigten, konfigurierbaren Zahlen: Eine <b>Verwarnung</b> zieht <b>{sancionadvertenciaaura} Aura</b> ab und bringt keine Sperre mit sich; eine <b>leichte</b> Sanktion zieht <b>{sancionleveaura} Aura</b> ab und sperrt das Konto für <b>{sancionlevedias}</b> Tage; eine <b>mittlere</b>, <b>{sancionmediaaura} Aura</b> und <b>{sancionmediadias}</b> Tage; und eine <b>schwere</b>, <b>{sanciongraveaura} Aura</b> und <b>{sanciongravedias}</b> Tage. Die Sanktion wird begründet, bleibt immer im Profil der sanktionierten Person sichtbar und wird angekündigt. Aura und Sperre erholen sich nicht von selbst: Wird der Einspruch angenommen, wird die Sanktion aufgehoben (oder herabgestuft) und die entsprechende Aura zurückgegeben.</p>';
UPDATE pages SET body = CONCAT(body, '\n\n', @t) WHERE slug = 'normas.de' AND body NOT LIKE '%{sancionleveaura}%';

SET @t = '<h2>Sanzioni</h2>
<p>Se qualcuno viola le regole, la moderazione può sanzionarlo. Ci sono quattro livelli, con cifre configurabili visibili qui: un <b>avvertimento</b> toglie <b>{sancionadvertenciaaura} di aura</b> e non comporta ban; una sanzione <b>lieve</b> toglie <b>{sancionleveaura} di aura</b> e blocca l''account per <b>{sancionlevedias}</b> giorni; una <b>media</b>, <b>{sancionmediaaura} di aura</b> e <b>{sancionmediadias}</b> giorni; e una <b>grave</b>, <b>{sanciongraveaura} di aura</b> e <b>{sanciongravedias}</b> giorni. La sanzione è motivata, resta sempre visibile nel profilo della persona sanzionata e viene notificata. L''aura e il ban non si recuperano da soli: se l''appello viene accolto, la sanzione viene ritirata (o ridotta) e l''aura corrispondente viene restituita.</p>';
UPDATE pages SET body = CONCAT(body, '\n\n', @t) WHERE slug = 'normas.it' AND body NOT LIKE '%{sancionleveaura}%';

SET @t = '<h2>Sanções</h2>
<p>Se alguém não cumprir as regras, a moderação pode sancioná-lo. Há quatro níveis, com números configuráveis visíveis aqui: um <b>aviso</b> retira <b>{sancionadvertenciaaura} de aura</b> e não implica banimento; uma sanção <b>leve</b> retira <b>{sancionleveaura} de aura</b> e bloqueia a conta por <b>{sancionlevedias}</b> dias; uma <b>média</b>, <b>{sancionmediaaura} de aura</b> e <b>{sancionmediadias}</b> dias; e uma <b>grave</b>, <b>{sanciongraveaura} de aura</b> e <b>{sanciongravedias}</b> dias. A sanção é fundamentada, fica sempre visível no perfil da pessoa sancionada e é notificada. A aura e o bloqueio não se recuperam sozinhos: se a apelação for aceite, a sanção é retirada (ou reduzida) e a aura correspondente é devolvida.</p>';
UPDATE pages SET body = CONCAT(body, '\n\n', @t) WHERE slug = 'normas.pt' AND body NOT LIKE '%{sancionleveaura}%';

SET @t = '<h2>Yaptırımlar</h2>
<p>Kuralları çiğneyen birine moderasyon yaptırım uygulayabilir. Burada görünen yapılandırılabilir sayılarla dört düzey vardır: bir <b>uyarı</b> <b>{sancionadvertenciaaura} aura</b> düşürür ve yasaklama getirmez; <b>hafif</b> bir yaptırım <b>{sancionleveaura} aura</b> düşürür ve hesabı <b>{sancionlevedias}</b> gün bloke eder; <b>orta</b> düzey <b>{sancionmediaaura} aura</b> ve <b>{sancionmediadias}</b> gün; <b>ağır</b> düzey ise <b>{sanciongraveaura} aura</b> ve <b>{sanciongravedias}</b> gün. Yaptırım gerekçelendirilir, yaptırım uygulanan kişinin profilinde her zaman görünür kalır ve bildirilir. Aura ve yasaklama kendiliğinden geri gelmez: itiraz kabul edilirse yaptırım kaldırılır (veya hafifletilir) ve buna karşılık gelen aura iade edilir.</p>';
UPDATE pages SET body = CONCAT(body, '\n\n', @t) WHERE slug = 'normas.tr' AND body NOT LIKE '%{sancionleveaura}%';

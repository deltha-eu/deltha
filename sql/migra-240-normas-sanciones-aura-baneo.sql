-- migra-240 (27/12/2026): aclaración del apartado «Sanciones» de /normas en los diez idiomas (migra-239).
-- El texto decía «El aura y el baneo no se recuperan solos», pero el baneo sí: cumplido su plazo, la cuenta se
-- desbloquea sola. Es el aura la que no vuelve al terminar el baneo; solo se devuelve si una apelación se resuelve
-- a favor (retirando la sanción o rebajándola de nivel). Se sustituye solo la frase afectada de cada idioma.
-- Idempotente: si la frase nueva ya está (o nadie editó la antigua en admin -> Páginas), no se toca nada.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;   -- igual que pages.body: evita «Illegal mix of collations» en INSTR/REPLACE con literales

SET @old = 'El aura y el baneo no se recuperan solos: si la apelación se acepta, se retira la sanción (o se rebaja) y se devuelve el aura que corresponda.';
SET @new = 'El baneo es temporal: cumplidos los días indicados, la cuenta se desbloquea automáticamente y la persona puede volver a participar. El aura que resta la sanción, en cambio, no se recupera al terminar el baneo: permanece rebajada salvo que se apele y la apelación se resuelva a favor (retirando la sanción o rebajándola de nivel), en cuyo caso se devuelve el aura que corresponda. Si no se apela o la apelación se desestima, el aura no vuelve. Esto vale también para la advertencia: no lleva baneo, pero el aura que resta tampoco se recupera sola.';
UPDATE pages SET body = REPLACE(body, @old, @new) WHERE slug = 'normas' AND INSTR(body, @old) > 0;

SET @old = 'L''aura i el bloqueig no es recuperen sols: si l''apel·lació s''accepta, es retira la sanció (o es rebaixa) i es torna l''aura que correspongui.';
SET @new = 'El bloqueig és temporal: passats els dies indicats, el compte es desbloqueja automàticament i la persona pot tornar a participar. L''aura que resta la sanció, en canvi, no es recupera en acabar el bloqueig: roman rebaixada tret que s''apel·li i l''apel·lació es resolgui a favor (retirant la sanció o rebaixant-la de nivell), cas en què es torna l''aura que correspongui. Si no s''apel·la o l''apel·lació es desestima, l''aura no torna. Això val també per a l''advertència: no porta bloqueig, però l''aura que resta tampoc no es recupera sola.';
UPDATE pages SET body = REPLACE(body, @old, @new) WHERE slug = 'normas.ca' AND INSTR(body, @old) > 0;

SET @old = 'A aura e o bloqueo non se recuperan sos: se a apelación se acepta, retírase a sanción (ou rebáixase) e devólvese a aura que corresponda.';
SET @new = 'O bloqueo é temporal: pasados os días indicados, a conta desbloquéase automaticamente e a persoa pode volver participar. A aura que resta a sanción, en cambio, non se recupera ao rematar o bloqueo: permanece rebaixada agás que se apel e a apelación se resolva a favor (retirando a sanción ou rebaixándoa de nivel), caso en que se devolve a aura que corresponda. Se non se apela ou a apelación se desestima, a aura non volve. Isto vale tamén para a advertencia: non leva bloqueo, pero a aura que resta tampouco se recupera soa.';
UPDATE pages SET body = REPLACE(body, @old, @new) WHERE slug = 'normas.gl' AND INSTR(body, @old) > 0;

SET @old = 'Aura eta blokeoa ez dira beren kasa berreskuratzen: apelazioa onartzen bada, zigorra kentzen da (edo jaisten) eta dagokion aura itzultzen da.';
SET @new = 'Blokeoa aldi baterakoa da: adierazitako egunak igaro ondoren, kontua automatikoki desblokeatzen da eta pertsonak berriro parte har dezake. Zigorrak kentzen duen aura, ordea, ez da berreskuratzen blokeoa amaitzean: jaitsita jarraitzen du, apelatzen ez bada eta apelazioak aldeko ebazpena ematen ez badu behintzat (zigorra kenduta edo maila jaitsita); kasu horretan dagokion aura itzultzen da. Apelatzen ez bada edo apelazioa ezesten bada, aura ez da itzultzen. Hori oharpenarentzat ere balio du: ez du blokeorik, baina kentzen duen aura ere ez da beren kasa berreskuratzen.';
UPDATE pages SET body = REPLACE(body, @old, @new) WHERE slug = 'normas.eu' AND INSTR(body, @old) > 0;

SET @old = 'Aura and the ban do not recover on their own: if the appeal is accepted, the sanction is withdrawn (or reduced) and the corresponding aura is returned.';
SET @new = 'A ban is temporary: once the days indicated have passed, the account is automatically unblocked and the person can take part again. The aura deducted by the sanction, however, does not come back when the ban ends: it stays reduced unless an appeal is made and the appeal is resolved in the user''s favour (withdrawing the sanction or reducing its level), in which case the corresponding aura is returned. If there is no appeal, or the appeal is rejected, the aura does not come back. This also applies to a warning: it carries no ban, but the aura it deducts does not recover on its own either.';
UPDATE pages SET body = REPLACE(body, @old, @new) WHERE slug = 'normas.en' AND INSTR(body, @old) > 0;

SET @old = 'L''aura et le bannissement ne reviennent pas d''eux-mêmes : si l''appel est accepté, la sanction est retirée (ou réduite) et l''aura correspondante est restituée.';
SET @new = 'Le bannissement est temporaire : une fois les jours indiqués écoulés, le compte est automatiquement débloqué et la personne peut de nouveau participer. L''aura retirée par la sanction, en revanche, n''est pas récupérée à la fin du bannissement : elle reste réduite sauf si un appel est formé et que l''appel est résolu en faveur de l''intéressé (retrait de la sanction ou réduction de son niveau), auquel cas l''aura correspondante est restituée. Sans appel, ou si l''appel est rejeté, l''aura ne revient pas. Cela vaut aussi pour l''avertissement : il n''entraîne aucun bannissement, mais l''aura qu''il retire ne revient pas non plus d''elle-même.';
UPDATE pages SET body = REPLACE(body, @old, @new) WHERE slug = 'normas.fr' AND INSTR(body, @old) > 0;

SET @old = 'Aura und Sperre erholen sich nicht von selbst: Wird der Einspruch angenommen, wird die Sanktion aufgehoben (oder herabgestuft) und die entsprechende Aura zurückgegeben.';
SET @new = 'Die Sperre ist vorübergehend: Nach Ablauf der angegebenen Tage wird das Konto automatisch entsperrt und die Person kann wieder teilnehmen. Die durch die Sanktion abgezogene Aura hingegen kommt nach Ende der Sperre nicht zurück: Sie bleibt reduziert, es sei denn, es wird Einspruch eingelegt und der Einspruch zugunsten der Person entschieden (Aufhebung der Sanktion oder Herabstufung ihrer Stufe); in diesem Fall wird die entsprechende Aura zurückgegeben. Ohne Einspruch oder wenn der Einspruch abgelehnt wird, kommt die Aura nicht zurück. Das gilt auch für die Verwarnung: Sie bringt keine Sperre mit sich, doch die von ihr abgezogene Aura erholt sich ebenfalls nicht von selbst.';
UPDATE pages SET body = REPLACE(body, @old, @new) WHERE slug = 'normas.de' AND INSTR(body, @old) > 0;

SET @old = 'L''aura e il ban non si recuperano da soli: se l''appello viene accolto, la sanzione viene ritirata (o ridotta) e l''aura corrispondente viene restituita.';
SET @new = 'Il ban è temporaneo: trascorsi i giorni indicati, l''account viene sbloccato automaticamente e la persona può tornare a partecipare. L''aura tolta dalla sanzione, invece, non si recupera alla fine del ban: resta ridotta a meno che non si faccia appello e l''appello venga accolto (ritirando la sanzione o riducendone il livello), nel qual caso viene restituita l''aura corrispondente. Se non si fa appello o l''appello viene respinto, l''aura non torna. Questo vale anche per l''avvertimento: non comporta ban, ma nemmeno l''aura che toglie si recupera da sola.';
UPDATE pages SET body = REPLACE(body, @old, @new) WHERE slug = 'normas.it' AND INSTR(body, @old) > 0;

SET @old = 'A aura e o bloqueio não se recuperam sozinhos: se a apelação for aceite, a sanção é retirada (ou reduzida) e a aura correspondente é devolvida.';
SET @new = 'O bloqueio é temporário: passados os dias indicados, a conta é desbloqueada automaticamente e a pessoa pode voltar a participar. A aura retirada pela sanção, porém, não é recuperada no fim do bloqueio: fica reduzida, a não ser que se apele e a apelação seja resolvida a favor (retirando a sanção ou reduzindo-lhe o nível), caso em que a aura correspondente é devolvida. Se não se apelar ou a apelação for indeferida, a aura não volta. O mesmo vale para o aviso: não implica bloqueio, mas a aura que retira também não se recupera sozinha.';
UPDATE pages SET body = REPLACE(body, @old, @new) WHERE slug = 'normas.pt' AND INSTR(body, @old) > 0;

SET @old = 'Aura ve yasaklama kendiliğinden geri gelmez: itiraz kabul edilirse yaptırım kaldırılır (veya hafifletilir) ve buna karşılık gelen aura iade edilir.';
SET @new = 'Yasaklama geçicidir: belirtilen günler geçince hesap otomatik olarak açılır ve kişi yeniden katılabilir. Yaptırımın düşürdüğü aura ise yasaklama bitince geri gelmez; yalnızca itiraz edilir ve itiraz kişinin lehine sonuçlanırsa (yaptırım kaldırılır veya düzeyi düşürülür) karşılık gelen aura iade edilir. İtiraz edilmezse ya da itiraz reddedilirse aura geri gelmez. Bu, uyarı için de geçerlidir: yasaklama getirmez, ancak düşürdüğü aura da kendiliğinden geri gelmez.';
UPDATE pages SET body = REPLACE(body, @old, @new) WHERE slug = 'normas.tr' AND INSTR(body, @old) > 0;

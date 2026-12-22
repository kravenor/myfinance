# Analisi feat/mortgage (mutui e prestiti)

> Obiettivo: far entrare il debito residuo di mutui e prestiti (personali, auto) nel patrimonio netto, oggi e nei mesi passati, e vedere piano, interessi e quota di casa già pagata.
> **Priorità (2026-12-22): nessun mutuo in corso.** L'analisi resta pronta: si parte dalla fase 1 quando c'è un debito reale da inserire; surroga e variabile solo con un mutuo che ne ha bisogno. Il mutuo ipotetico negli scenari (3.9) è indipendente ed è implementato in `feat/scenario-loan-calculator`.
> Dipende da `feat/real-estate` (immobili negli investimenti), da unire prima. I numeri di riga si riferiscono a quel branch.

## 1. Flusso attuale

- **Nessun concetto di debito.** I tipi di conto sono `cash`, `bank`, `card`, `investment`, `other` ([migration](../../backend/database/migrations/2026_05_19_170000_create_accounts_table.php)). Con gli immobili la casa entra nel patrimonio a valore pieno, il mutuo no: casa da 200.000 € e debito di 128.000 € danno +200.000 € invece di +72.000 €.
- **Patrimonio**: [ReportService::cumulativeBalance()](../../backend/app/Services/ReportService.php#L657) somma i saldi di tutti i conti a una data. `netWorth()` lo richiama per ogni mese, `summary()` per la dashboard, `cashFlowForecast()` come punto di partenza.
- **Rata**: è un'uscita unica, inserita a mano, importata dall'estratto conto o generata da una ricorrente ([RecurringTransactionRunner](../../backend/app/Services/RecurringTransactionRunner.php)). Quota capitale e quota interessi non sono distinte, quindi tutta la rata riduce il patrimonio, anche la parte che estingue il debito.
- **Previsione del patrimonio** ([cashFlowForecast()](../../backend/app/Services/ReportService.php#L285)): sottrae le rate future per intero, con lo stesso errore.
- **Ripiego possibile oggi**: conto `other` con saldo iniziale negativo e, ogni mese, un giroconto per il capitale più un'uscita per gli interessi. Funziona, ma le due quote cambiano a ogni rata, una ricorrente ha importo fisso e l'estratto conto porta una riga sola: va tutto spezzato a mano.
- **Trovato durante l'analisi**: `accounts.include_in_net_worth` è salvato ed esposto dall'API, ma nessun calcolo lo legge e nessuna schermata lo mostra. Non è parte di questo lavoro.

## 2. Modifiche da apportare

**Approccio confermato (2026-12-22): il debito si calcola dal piano di ammortamento, la rata resta un'uscita unica.** Patrimonio = saldi dei conti − debito residuo alla data.

| Approccio | Pro | Contro |
|---|---|---|
| **A. Debito calcolato dal piano** (confermato) | Nessun movimento da spezzare, compatibile con import e ricorrenti, storico corretto da subito, nessun doppio conteggio | Il debito segue il piano, non i pagamenti: una rata saltata va corretta a mano |
| B. Conto «debito» con movimenti capitale/interessi | Tutto nel registro | Ogni rata importata va spezzata; ricorrente e import possono contare due volte |
| C. Saldo del debito aggiornato a mano | Il più semplice | Va aggiornato ogni mese, storico assente |

Il lavoro si divide in fasi, ognuna rilasciabile da sola:

1. **Base** (risolve il patrimonio): tabelle `loans` e `loan_events`, calcolo del piano, API, debito in `ReportService`, pagina e dashboard. Vale per mutui e prestiti: stesso calcolo, immobile facoltativo, TAN 0 per i finanziamenti a tasso zero. Un variabile si gestisce già, inserendo a mano ogni nuovo tasso.
2. **Surroga**: registrazione del passaggio a un nuovo mutuo e simulatore di convenienza.
3. **Tasso variabile automatico**: Euribor scaricato dalla BCE, revisioni calcolate da sole.
4. **Solo se serve**: simulazione di un'estinzione parziale, interessi per anno per la dichiarazione dei redditi.

A parte, senza dipendere dalle fasi: **mutuo o prestito ipotetico negli scenari** (3.9).

Fuori scope: ammortamento all'italiana, preammortamento, rate non mensili, variabile a rata costante e durata variabile, TAEG e spese accessorie, confronto automatico con le offerte di mercato.

## 3. Dettaglio dei fix

### 3.1 Schema dati

`loans`

| Colonna | Tipo | Note |
|---|---|---|
| `user_id` | FK cascade | trait `BelongsToUser` |
| `name` | string(120) | |
| `currency` | string(3), default `EUR` | |
| `principal` | decimal(15,2) | capitale erogato (la propria parte, se cointestato) |
| `annual_rate` | decimal(6,3) | TAN iniziale in %, 0 ammesso |
| `installments` | unsignedSmallInteger | numero di rate mensili, 1–600 |
| `disbursed_on` | date | da qui esiste il debito |
| `first_payment_on` | date | il giorno fissa la scadenza mensile |
| `investment_holding_id` | FK nullable, `nullOnDelete` | immobile finanziato, solo `real_estate` |
| `recurring_transaction_id` | FK nullable, `nullOnDelete` | ricorrente che paga la rata, serve alla previsione (3.4) |
| `notes` | text nullable | |

`loan_events`: `user_id`, `loan_id` (cascade), `occurred_on`, `type`, `value` decimal(15,3), `effect` nullable. Indice `(loan_id, occurred_on, id)`.

| `type` | `value` | Effetto |
|---|---|---|
| `rate` | nuovo TAN | ricalcola la rata sulle rate residue; su un variabile vale fino alla revisione successiva |
| `prepayment` | importo versato | `effect = term` accorcia la durata, `installment` abbassa la rata |
| `balance` | debito residuo certificato dalla banca | riallinea il piano e ricalcola la rata sulle rate residue |
| `payoff` | – | estinzione totale: debito 0 da quella data (es. vendita della casa) |

Un evento è ciò che accade **dentro** un contratto. Se cambia il contratto (surroga, rinegoziazione di durata o tipo di tasso) si crea un nuovo mutuo collegato, vedi 3.7. Le colonne di surroga e variabile arrivano con le rispettive fasi.

Il debito residuo **non si salva**: è derivato, come le posizioni degli investimenti lo sono dal registro.

### 3.2 `App\Support\LoanSchedule`

- Rata = `C × r / (1 − (1 + r)^−n)`, con `r` = TAN / 12; se `r = 0`, `C / n`.
- Conti in **centesimi interi**: interessi arrotondati a ogni rata (mezzo centesimo per eccesso), l'ultima rata chiude il residuo a zero.
- Scadenze da `Cadence::advance()` ancorate al giorno di `first_payment_on`, poi `BusinessDay::next()`: stesse regole delle ricorrenti, così cassa e debito si muovono lo stesso giorno.
- Un evento vale dalla prima rata successiva alla sua data. Gli interessi dei giorni intermedi non si calcolano: lo scarto con la banca è piccolo e si corregge con `balance`.
- Uscita: righe `{data, rata, interessi, capitale, residuo}` e `balanceAt($data)`: 0 prima di `disbursed_on`, il capitale erogato fino alla prima rata, 0 a mutuo estinto.

Valori di riferimento per i test (150.000 €, TAN 3%, 300 rate):

| Caso | Rata | Residuo dopo 60 rate | Rate totali | Interessi totali |
|---|---|---|---|---|
| Base | 711,32 | 128.258,00 | 300 | 63.394,69 |
| TAN al 4% dopo la 60ª | 777,22 | 128.258,00 | 300 | 79.211,39 |
| 20.000 € dopo la 60ª, minore durata | 711,32 | 108.258,00 | 252 | 49.085,79 |
| 20.000 € dopo la 60ª, minore rata | 600,40 | 108.258,00 | 300 | 56.774,02 |

Negli ultimi due casi il residuo è già al netto del versamento.

### 3.3 API e validazione

- `apiResource('loans')`, `GET loans/{loan}/schedule`, `loans.events` annidata con `scoped()`, come `investment-holdings.transactions`.
- **IDOR**: `investment_holding_id` e `recurring_transaction_id` con `Rule::exists` filtrato su `user_id`; il primo anche su `asset_type = real_estate`, il secondo su `type = expense`. Policy che estende `OwnedByUserPolicy`. Le nuove rotte vanno aggiunte a `TenantIsolationTest`.
- Limiti: 600 rate, 20 mutui per utente, 200 eventi per mutuo, TAN 0–30.
- Coerenza: `first_payment_on >= disbursed_on`, eventi non prima dell'erogazione, estinzione non superiore al residuo a quella data. Modificare o eliminare un evento rivalida quelli successivi.

### 3.4 Patrimonio e previsione ([ReportService](../../backend/app/Services/ReportService.php))

- `cumulativeBalance()`: sottrae il residuo di ogni mutuo, convertito al tasso della data. Copre dashboard, storico e base della previsione.
- `summary()`: nuovi campi `assets` e `liabilities`, più la lista dei mutui con il residuo. `net_worth` mantiene nome e formato.
- `cashFlowForecast()`: la rata è già fra le uscite, quindi va **riaggiunta la quota capitale** del mese:
  - in `projected_net_worth` solo se il mutuo ha una ricorrente attiva collegata. Senza, la rata non è fra le uscite previste e aggiungere il capitale gonfierebbe la linea;
  - in `projected_net_worth_with_history` sempre: la rata è nella ricorrente o nella mediana storica.
- **Prestazioni**: `netWorth()` arriva a 10 anni, cioè 120 chiamate. Mutui ed eventi si caricano una volta per richiesta e il piano si calcola una volta sola, come già fa `movementsByHolding()`. Nessuna query aggiuntiva per mese.

### 3.5 Frontend

- Nuova `LoansView.vue` (rotta `/loans`, voce di menu «Mutui e prestiti»): elenco con debito residuo, rata, prossima scadenza, fine prevista e interessi residui; form; eventi; piano richiudibile.
- Con un immobile collegato: valore, debito e **quota netta** (valore − debito).
- Avviso se l'importo della ricorrente collegata è diverso dalla rata calcolata, utile dopo un cambio di tasso. Nessuna modifica automatica della ricorrente.
- Dashboard: «Attività» e «Debiti» sotto il patrimonio netto, solo se esiste un mutuo.
- Aiuto nel form: se la casa è inserita con quantità 0,5, va inserita anche solo la propria metà del mutuo.

### 3.6 Mutuo già in corso

Consigliato inserire i dati originali del contratto più gli eventi: lo storico è corretto dall'inizio. In alternativa si parte da oggi con il debito residuo e le rate mancanti, ma prima di quella data il debito risulta 0 e il grafico del patrimonio mostra un gradino.

### 3.7 Surroga (fase 2)

La surroga (art. 120-quater TUB) sposta il mutuo a un'altra banca: la nuova estingue il debito con la vecchia e da lì valgono tasso, durata e tipo di tasso nuovi. Per il cliente è gratuita. Nel patrimonio non deve succedere nulla: stesso debito, creditore diverso.

**Modello: un nuovo mutuo collegato al precedente**, non un evento.
- `loans.refinanced_from_id`: FK nullable a `loans`, `nullOnDelete`, **unique** (un solo successore).
- La chiusura del vecchio mutuo **si deriva**: il suo residuo è 0 dal `disbursed_on` del successore. Con un'unica data non possono disallinearsi, e se elimini il nuovo mutuo il vecchio torna attivo da solo.
- Perché non un evento: dovrebbe portare con sé tasso, spread, indice, durata, giorno di scadenza e ricorrente, cioè un intero contratto. La stessa struttura copre anche rinegoziazione e **sostituzione** (nuovo mutuo con liquidità aggiuntiva).

`POST loans/{loan}/refinance` crea il nuovo mutuo in una transazione DB:
- capitale proposto = residuo calcolato alla data, modificabile con quello del conteggio della banca. Se differisce oltre l'1% si avvisa ma non si blocca, perché può essere una sostituzione;
- immobile ereditato dal vecchio mutuo; ricorrente nuova da collegare, con il promemoria di chiudere la vecchia;
- rifiutata se il mutuo è già estinto o surrogato, o se la data precede l'ultimo evento.

Le catene non possono formare cicli: il collegamento si imposta solo qui, mai dal form. L'elenco mostra i mutui attivi, con i precedenti richiudibili e gli interessi totali della catena.

**Cassa**: il passaggio tra banche non tocca i conti dell'utente, quindi non genera movimenti. Gli interessi maturati fino al giorno della surroga sono una normale uscita; l'eventuale liquidità aggiuntiva va registrata come entrata.

**Simulatore**: `GET loans/{loan}/refinance-preview` con data, TAN, rate e costi. Non salva nulla e restituisce per entrambi rata, interessi residui, fine prevista e differenza. Esempio sul mutuo base dopo 60 rate (residuo 128.258,00 €, rata 711,32, interessi residui 42.457,49):

| Offerta | Rata | Interessi residui | Differenza interessi |
|---|---|---|---|
| 2,5%, 240 rate (stessa durata) | 679,64 | 34.856,40 | −7.601,09 |
| 2,5%, 180 rate | 855,21 | 25.679,94 | −16.777,55 |
| 2,5%, 300 rate | 575,39 | 44.357,76 | **+1.900,27** |

L'ultima riga è il motivo per cui serve: rata più bassa di 136 € e tasso migliore, ma si paga di più. La pagina deve mostrare sempre rata **e** interessi totali. Con un'offerta a tasso variabile il confronto usa l'indice attuale e mostra anche il caso con l'indice a +1 e +2 punti.

### 3.8 Tasso variabile (fase 3)

TAN = indice (Euribor) + spread, aggiornato a ogni revisione. Colonne su `loans`:

| Colonna | Tipo | Note |
|---|---|---|
| `rate_index` | nullable: `euribor_1m`, `euribor_3m`, `euribor_6m` | null = tasso fisso |
| `spread` | decimal(6,3) nullable | obbligatorio con l'indice |
| `review_months` | tinyint nullable | 1, 3 o 6, contati da `first_payment_on` |
| `rate_floor`, `rate_cap` | decimal(6,3) nullable | TAN minimo e massimo; il minimo è spesso pari allo spread |
| `principal_plan` | `recalculated` / `fixed` | vedi sotto |

`annual_rate` resta il TAN iniziale, valido fino alla prima revisione.

**Due metodi di calcolo**, entrambi in uso: la scelta è scritta nel contratto e va chiesta nel form.
- `recalculated`: a ogni revisione la rata si ricalcola sul residuo e sulle rate mancanti.
- `fixed`: le quote capitale restano quelle del piano iniziale, cambiano solo gli interessi. Il debito residuo **non dipende dal tasso**, quindi per il patrimonio è esatto anche se l'indice è stimato.

Stesso mutuo base, 3% per 60 rate, 4% per altre 60, poi 2,5%:

| Metodo | Rata 61 | Rata 121 | Residuo dopo 120 rate | Interessi totali |
|---|---|---|---|---|
| `recalculated` | 777,22 | 700,62 | 105.073,69 | 65.424,05 |
| `fixed` | 818,20 | 668,40 | 103.002,19 | 65.030,08 |

Con `fixed` un'estinzione parziale toglie le ultime quote (`term`) o le riduce tutte in proporzione (`installment`); `balance` le riduce in proporzione.

**Fonte dell'indice**: API pubblica della BCE, senza chiave, serie mensili `FM/M.U2.EUR.RT.MM.EURIBOR{1,3,6}MD_.HSTA`. Provata il 2026-12-22: tutte e tre rispondono, 1 e 6 mesi con lo storico dal 1999 (~29 KB per serie), ultimo dato novembre 2026 (3 mesi: 2,787%). È **lenta**: 14–23 secondi, e una richiesta su quattro è scaduta a 40. Quindi mai durante una richiesta web.
- Tabella globale `interest_rates` (`rate_index`, `month`, `value` decimal(8,5) **con segno**: l'Euribor è stato negativo), unique `(rate_index, month)`, come `exchange_rates`.
- Comando `interest-rates:fetch`, ogni giorno alle 06:20: scarica solo gli indici usati da un mutuo e solo se manca il mese precedente. Timeout 60 s; se fallisce riprova il giorno dopo.
- Un mutuo variabile appena creato usa `annual_rate` finché l'indice non è arrivato.

**Applicazione**: a ogni revisione si usa la media del mese precedente; se manca, l'ultimo valore disponibile. Per le rate future vale l'ultimo indice noto, e la pagina deve dire che è una stima.

**Scarto rispetto alla banca**: i contratti usano spesso il valore di un giorno preciso invece della media mensile, e a volte la base 365 invece di 360 (con un indice al 2,8% sono circa 0,04 punti). Non si modellano queste varianti: un evento `rate` con il TAN comunicato dalla banca sostituisce il calcolo fino alla revisione successiva, `balance` riallinea il debito.

**Avviso facoltativo**: notifica quando una revisione cambia la rata, con l'invito ad aggiornare la ricorrente collegata.

### 3.9 Mutuo o prestito ipotetico negli scenari (indipendente)

Risponde a «quanto mi resta al mese se compro casa?». Gli scenari accettano già uscite una tantum e mensili con data di fine: anticipo e rata si possono inserire oggi, ma la rata va calcolata altrove.

- In [ForecastView](../../frontend/src/views/ForecastView.vue), nella finestra delle voci, un riquadro «Calcola la rata» ([LoanCalculator](../../frontend/src/components/LoanCalculator.vue)) con importo, TAN, durata in mesi e data della prima rata. Mostra rata, interessi totali e la rata con tasso a +1 e +2 punti; confermando compila il form delle voci (uscita mensile, `starts_on`, `ends_on`, descrizione), che l'utente salva come sempre.
- Solo frontend: funzione pura con la formula di 3.2 in `src/lib/loan.ts`, con il suo test. Nessuna tabella, API o migration. Il mutuo base (711,32 €) è il caso di prova.
- Anticipo, notaio e imposte restano voci una tantum.

Limiti: l'orizzonte arriva a 24 mesi e lo scenario mostra il residuo mensile, non patrimonio né debito. Uno scenario può solo aggiungere voci: un affitto che cessa si simula con un'entrata mensile dello stesso importo.

## 4. Impatti e possibili regressioni

Riferimento: `master`, dopo l'unione di `feat/real-estate`.

- **Senza mutui non cambia nulla**: `NetWorthHistoryTest`, `ReportTest`, `AdvancedReportTest`, `MultiCurrencyTest` e `InvestmentHoldingTest` devono passare senza modifiche.
- **Il patrimonio scende** appena si inserisce un mutuo, anche nei mesi passati: è l'effetto voluto, da spiegare nella pagina.
- **Somma dei conti ≠ patrimonio**: da verificare ogni schermata che li affianca, soprattutto la dashboard.
- **Uscite e tasso di risparmio invariati**: la rata resta per intero fra le uscite. È una vista di cassa, coerente con budget e categorie, ma il capitale rimborsato non appare come risparmio.
- **Estinzione parziale**: l'evento riduce il debito, l'uscita di cassa va registrata a parte. Se manca una delle due, il patrimonio è sbagliato di quell'importo: il form deve ricordarlo.
- **Rata pagata in ritardo o saltata**: il debito scende comunque alla scadenza. Si corregge con un evento `balance`.
- **Eliminazioni**: cancellare immobile o ricorrente scollega il mutuo senza eliminarlo. Senza ricorrente la previsione smette di riaggiungere il capitale.
- **Rendimenti degli investimenti**: XIRR e TWR restano calcolati sul valore pieno della casa, senza effetto leva.
- **Surroga**: il giorno del passaggio il patrimonio deve restare uguale, salvo lo scarto fra residuo calcolato e conteggio della banca. Test: nessun giorno con entrambi i debiti o con nessuno dei due; eliminando il nuovo mutuo il vecchio torna attivo.
- **Ricorrente vecchia dimenticata attiva** dopo una surroga: rate doppie in cassa e nelle previsioni. La pagina avvisa se un mutuo chiuso ha ancora una ricorrente attiva.
- **Variabile**: un dato BCE rivisto cambia anche residui e rate passati (solo con `recalculated`). Test su floor, cap, indice negativo e indice mancante.
- **BCE non raggiungibile**: si continua con l'ultimo indice noto, nessuna pagina deve attendere la rete.
- **Privacy**: aggiungere i tassi di riferimento BCE alle fonti in [PrivacyView](../../frontend/src/views/PrivacyView.vue). Alla BCE arriva solo il codice della serie.
- **Licenza**: le condizioni di riuso dell'Euribor vanno verificate prima di un eventuale uso oltre quello personale, come per le quotazioni ([ADR 0001](../adr/0001-ordine-autofetch-vs-multitenant.md)).
- **Da verificare a mano**: confronto con il piano reale della banca su almeno tre rate, cambio di tasso, mutuo in valuta diversa da quella base, layout mobile del piano.

### Decisioni aperte

| # | Decisione | Proposta |
|---|---|---|
| D1 | Debito calcolato dal piano o registrato nei movimenti | **Confermata: calcolato (approccio A)** |
| D2 | Solo mutui o anche prestiti personali e auto | **Confermata: anche prestiti**, stessa tabella e immobile facoltativo |
| D3 | Rata fra le uscite per intero o solo interessi | **Confermata: per intero**, come oggi |
| D4 | Surroga come nuovo mutuo collegato o come evento | Nuovo mutuo collegato (3.7) |
| D5 | Euribor automatico o tassi inseriti a mano | Automatico, con il valore della banca che prevale (3.8) |
| D6 | Metodo del variabile da supportare | Da decidere con un contratto reale; proposta: entrambi |
| D7 | Fase 4 | Rimandata, dopo aver usato le prime tre |

D1 va registrata in un ADR (`docs/adr/0003-debito-calcolato-dal-piano.md`): è la scelta più costosa da cambiare dopo.

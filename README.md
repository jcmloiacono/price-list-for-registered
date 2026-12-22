# Bricosat – Listini Danea

Il negozio usa il Listino 1 per i visitatori e il Listino 2 per chi ha effettuato l’accesso, amministratori inclusi. Il Listino 2 vale anche se superiore al Listino 1. Il prezzo originale viene barrato solo se il cliente vede una riduzione.

Se il Listino 2 manca, è pari a zero o non è valido, si usa il Listino 1. In assenza di prezzi applicabili si mantengono i prezzi di WooCommerce. Gli importi dei prodotti conservano i decimali di Danea. Confezioni e box mantengono i propri supplementi.

I visitatori vedono un link alla registrazione sotto il prezzo nelle schede prodotto, nel catalogo e nelle tabelle delle varianti. Il link apre la scheda Registrati di Woodmart. Scompare dopo l’accesso o se WooCommerce disattiva la registrazione nella pagina Il mio account.

Dopo la registrazione o l’accesso il cliente torna al prodotto da cui ha aperto il modulo. La destinazione è specifica di ciascuna scheda del browser e viene mantenuta anche dopo un errore di compilazione. Per le righe delle varianti si torna alla pagina del gruppo. Senza un prodotto pubblico valido si mantiene la destinazione prevista da WooCommerce.

## Installazione

- Attivare WooCommerce e Bricosat – Listini Danea con PHP 8.0 o successivo.
- Per le nuove importazioni usare Easyfatt Sync dalla versione 1.5.1. Impostare il Listino 1 come principale e lasciare disattivata l’offerta pubblica. Il file Danea deve contenere entrambi i listini nella modalità scelta, netta o ivata.
- Per visualizzare anche il prezzo barrato nei totali delle confezioni usare Bricosat Product Groups dalla versione 1.4.17.
- Escludere dalla cache condivisa le richieste degli utenti autenticati. Dopo l’attivazione o la disattivazione svuotare le eventuali cache di pagina.

## Sincronizzazione e verifica

Il plugin legge i vecchi valori di Danea nei campi meta_product_netprice1 e meta_product_netprice2 o nei corrispondenti campi grossprice. Le nuove importazioni hanno precedenza e salvano i valori in campi privati con prefisso _bricosat_. Gli aggiornamenti incrementali mantengono i campi omessi. L’importazione completa azzera i listini omessi per gli articoli aggiornati.

Controllare lo stesso articolo in una finestra privata e con un account cliente. Verificare anche la ricerca per prezzo, le quantità e il carrello dopo l’accesso. L’editor dei prodotti continua a mostrare i prezzi salvati da WooCommerce. Disattivando il plugin, la vetrina torna a usare quei prezzi.

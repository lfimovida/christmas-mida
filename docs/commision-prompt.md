Our goal is to review the current commission logic and specially import the existing wallet information.
You will see that the mechanism is already quite advanced right now: insurances closed on that month and credits in status escriturado that the financial role marked as available for commission will be considered for the calculations. 
We also have some logic for the wallet, people need to have at least a year of being in the company to be considered. We started with the website on the 1st of January of 2026 but there is much work that comes from before. We have an history of the previous production in xlsx format at "C:\Repos\lf-seguros-web\docs\carteira.xlsx" (Tell me if you prefer other format). Each tab has the name "Carteira do Agente 001", with 001 in this case being the code of agent that we already track internally in our database, we can use that to match productions. Then on the top we have (for example):

Numero do Agente:		  1
Nome:		CEO_ Francisco Barbosa
Data Entrada		01/09/2019
Ultimo Registot:		2 de fevereiro de 2026
Carteira do Agente :		 65 754,82 € 

This can be useful information. Then the table itself, starting on row 7 with the headers:
Nº Apólice	
Dia inicio	
Tipo de apolice	
NIF	Fracionamento	 
Valor Cobrado 	 
Total Anualizado 	
Activo/ Não Activo 	
Data de Anulação				

We will need to come up with a way to upload this information. We should generate a script or a tool to import this information. We can connect with the dev database, with the .env having the information of the dev db.

Some other relevant information, L&F is an agent themselves of Real Vida Seguros. So every month they get some docs with the information about the different insurances. We upload those on "Gerar Comissões" (financial role) to match the information generated in our plataform with what comes from them (on the RVS docs we don't have the information about who exactly generated the lead, since there we only have the agent code). There are multiple docs, with examples available at C:\Repos\lf-seguros-web\docs\rvs.

Some other notes I got about behavior, which are more edge cases/fixes and that we need to confirm after we import things:
- Right now the "Resumo" button on the commision has the information of the month that it was generated (example if it was generated in the 1st of february it says february) but it should say the month for which it was generated (in the xample, it should say January)
- We need to keep track of an history of roles since the commisions may depend on the roles. We need to see if this is defined somewhere on the excels (if there was or not a change) or if we need to request that list to the client. Right now we only have a date field and then the role. We will need to also show, on the registos internos edit a history of changes and allow edit there. In case of edits there we need to ask if this should trigger a recalculation of commissions or not.
- The excel is the single source of truth but it has a problem. Right now it has outdated prices for the policies since they didn't have easy access to RVS information to get updated prices. We need to keep track of price changes on the policies and adapt commisisons accordingly.
- The client said that we need to have one more date field on the registo interno. We need to have a "Data de registo" which is the date they were registered on the platform (for example, that they started as a trainee) and data de entrada (the date that will be considered for the wallet, the date they started as a consultant or other). In my opinion if we implement the history of roles this won't be necessary, as we can just use for calculations the first date in which they were not a trainee.
- Right now commission percentages are defined on the code which is not good. The financial role and CEO should have a page to define this commisions. Once again, we need to keep track of the history (they may change in time) and can affect commision calculations.
- We need to take care of the cancelled. We already have some logic but we should confirm it in light of everything discussed here.
- After we finish we can remove under god mode the generate commisions and commission options on the starting page of the financial role, consultor, etc all of them.
- The financial also has a wallet page if I am not mistaken and some dashboards under god mode. We can analyze and in the end remove them from under god mode and ensure they are corret.

Please take a look into the existing codebase and update the md files with your findings. Update the memory along the way. This same prompt can be stored since it has valuable information
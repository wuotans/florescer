# Florescer — Minha jornada FIV

Aplicativo web responsivo para acompanhamento educativo da jornada de fertilização in vitro. Frontend em HTML/CSS/JavaScript, backend PHP e banco MySQL/MariaDB.

## Funcionalidades
- Cadastro de contas, login e logout.
- Jornada individual, calendário, medicamentos previamente prescritos, diário emocional e biblioteca.
- Armazenamento no servidor, isolamento por usuário, controle de versão dos registros e exclusão de conta.
- Senhas armazenadas com hash, consultas preparadas, sessões com cookies HttpOnly/SameSite, HTTPS obrigatório em hospedagem, proteção CSRF, limitação de tentativas e criptografia autenticada AES-256-GCM para o conteúdo da jornada. Não armazena registros clínicos no localStorage.

## Instalação na HostGator (cPanel)
1. Selecione PHP **8.2 ou superior**, com PDO MySQL e OpenSSL habilitados.
2. Em **Bancos de dados MySQL**, crie o banco e um usuário com senha forte. Atribua as permissões de importação e uso do banco.
3. No phpMyAdmin, selecione o banco e importe `database/schema.sql`.
4. Envie `index.html`, `style.css`, `app.js`, `.htaccess` e a pasta `api/` para a raiz do domínio/subdomínio (ou subpasta exclusiva). Inclua arquivos ocultos. Não publique `database/`, `tests/` ou `.github/`.
5. Copie `api/config.example.php` como `api/config.php` e informe os dados do banco. **Nunca envie o config.php ao GitHub.** Preferencialmente, mantenha a configuração fora de public_html e defina `FLORESCER_CONFIG_FILE` com o caminho absoluto.
6. Gere uma chave exclusiva de 32 bytes com `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'` e configure `app_key`. Guarde uma cópia protegida, separada dos backups do banco: sem ela, registros criptografados não poderão ser recuperados. Não altere a chave sem um plano de migração.
7. Habilite HTTPS/AutoSSL. Abra o endereço do app em HTTPS, crie duas contas fictícias e valide o isolamento entre elas.
8. Após instalar o schema, limite as permissões do usuário de runtime a SELECT, INSERT, UPDATE e DELETE quando possível.

Alternativamente, use variáveis de ambiente `FLORESCER_DB_HOST`, `FLORESCER_DB_PORT`, `FLORESCER_DB_NAME`, `FLORESCER_DB_USER`, `FLORESCER_DB_PASSWORD`, `FLORESCER_APP_KEY` (Base64), `FLORESCER_ALLOW_REGISTRATION` (true/false). Não exponha credenciais ao navegador ou logs.

## Desenvolvimento local

Configure banco, importe o schema e configure o arquivo ou as variáveis de ambiente. Defina `FLORESCER_ALLOW_INSECURE_LOCALHOST=true` apenas para desenvolvimento em localhost. Execute `php -S 127.0.0.1:8080` na raiz. Abra http://127.0.0.1:8080. Para os testes, utilize exclusivamente um banco descartável.

## Testes
- `node --check app.js` e `php -l api/index.php`.
- `python3 tests/integration.py` (servidor local e banco de teste configurados).
- O workflow CI roda a validação de sintaxe e o teste de integração com MySQL isolado.

## Antes de usar com pacientes reais

**Versão de avaliação, não apta a produção clínica.** Utilize dados fictícios até completar revisão profissional, avaliação de segurança, privacidade e requisitos aplicáveis da LGPD. Não há validação de e-mail, recuperação de senha, MFA, painel da clínica, auditoria clínica, política de retenção de backups, notificações automáticas nem integração com prescrição. A base armazena o e-mail da conta sem criptografia de campo, e a exclusão da conta não remove cópias de segurança preexistentes. Defina as responsabilidades sobre tratamento de dados, acesso, incidentes, disponibilização de informações e retenção antes de lançamento. A jornada não oferece diagnóstico, tratamento ou prescrição.

## Referências educativas

- [NHS — IVF](https://www.nhs.uk/tests-and-treatments/ivf/)
- [HFEA — In vitro fertilisation](https://www.hfea.gov.uk/treatments/explore-all-treatments/in-vitro-fertilisation-ivf/)

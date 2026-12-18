# Headless Chromium for the web journeys (App\Journey), driven through Playwright's WebSocket server.
# The version must match playwright-core in package.json.
FROM mcr.microsoft.com/playwright:v1.66.0-noble

RUN npm install --global --no-audit --no-fund playwright@1.66.0

USER pwuser
WORKDIR /home/pwuser
EXPOSE 3000
CMD ["playwright", "run-server", "--port", "3000", "--host", "0.0.0.0"]

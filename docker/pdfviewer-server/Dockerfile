# PDF Viewer web service that keeps loaded documents in Redis (see Program.cs). Built by docker-compose.yml.
FROM mcr.microsoft.com/dotnet/sdk:10.0.404-noble AS build
ARG TARGETARCH
WORKDIR /src
COPY PdfViewerServer.csproj ./
# Publish for this platform only: the Syncfusion packages ship Pdfium and Skia for every OS otherwise.
RUN RID="linux-$(case "$TARGETARCH" in arm64) echo arm64 ;; *) echo x64 ;; esac)" \
    && echo "$RID" > /tmp/rid \
    && dotnet restore -r "$RID"
COPY *.cs ./
RUN dotnet publish --no-restore -c Release -r "$(cat /tmp/rid)" --self-contained false -o /app

FROM mcr.microsoft.com/dotnet/aspnet:10.0.15-noble
# Syncfusion loads Pdfium through dlopen from "libdl", which Ubuntu only ships as libdl.so.2.
RUN ln -s libdl.so.2 "/usr/lib/$(uname -m)-linux-gnu/libdl.so"
WORKDIR /app
COPY --from=build /app ./
ENV ASPNETCORE_HTTP_PORTS=80 \
    # Compact the large object heap (page images, documents) instead of growing it; see mem_limit in compose.
    DOTNET_GCConserveMemory=9
EXPOSE 80
# Docker lets unprivileged users bind ports below 1024 inside a container, so port 80 works as `app`.
USER $APP_UID
ENTRYPOINT ["dotnet", "PdfViewerServer.dll"]
